<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Feedback;
use App\Models\Guest;
use App\Models\HousekeepingTask;
use App\Models\MaintenanceRequest;
use App\Models\Membership;
use App\Models\MessageLog;
use App\Models\Room;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\AutomationService;
use App\Services\HousekeepingService;
use App\Services\LoyaltyService;
use App\Services\DashboardService;
use App\Services\StayService;
use App\Support\Audit;
use Illuminate\Http\Request;

class OperationsController extends Controller
{
    public function dashboard(Request $r, DashboardService $dash)
    {
        if (! $r->user()->allowed('dashboard.view')) {
            foreach (['housekeeping' => 'app.housekeeping', 'maintenance' => 'app.maintenance', 'pos' => 'app.pos'] as $m => $route) if ($r->user()->allowed("$m.view")) return redirect()->route($route);
            return redirect()->route('app.profile');
        }
        if (! \App\Models\Property::exists()) return redirect()->route('app.resource.create', 'properties');
        $m = \App\Support\Tenancy::current()->membership();
        $money = $r->user()->allowed('accounting.view') || $r->user()->allowed('payments.view');
        $s = $dash->settings($m, $r->input('view'), $r->input('days'));
        return view('app.dashboard', ['s' => $s, 'm' => $dash->data($s, $money), 'money' => $money, 'setup' => ! Room::exists()]);
    }

    /** Saved for this person in this organization only. */
    public function saveDashboard(Request $r)
    {
        $m = \App\Support\Tenancy::current()->membership();
        $pref = $m->preferences ?? [];
        if ($r->boolean('reset')) unset($pref['dashboard']);
        else {
            $d = $r->validate(['properties' => 'nullable|array', 'properties.*' => $this->mine(\App\Models\Property::class), 'days' => ['required', \Illuminate\Validation\Rule::in(array_keys(DashboardService::PERIODS))], 'boxes' => 'nullable|array', 'boxes.*' => \Illuminate\Validation\Rule::in(array_keys(DashboardService::BOXES))]);
            $ids = array_map('intval', $d['properties'] ?? []);
            $offered = array_keys(array_filter(DashboardService::BOXES, fn ($b, $k) => $k !== 'compare' || \App\Models\Property::count() > 1, ARRAY_FILTER_USE_BOTH));
            // All ticked is stored as "all", so a guest house added later appears by itself.
            $pref['dashboard'] = ['properties' => count($ids) === \App\Models\Property::where('is_active', true)->count() ? [] : $ids, 'days' => (int) $d['days'], 'hidden' => array_values(array_diff($offered, $d['boxes'] ?? []))];
        }
        $m->forceFill(['preferences' => $pref])->saveQuietly();
        return $this->ok('Dashboard saved.', route('app.home'));
    }

    private function staff() { return Membership::with('user')->where('is_active', true)->get()->pluck('user.name', 'user_id'); }

    // ---- Housekeeping ----

    public function housekeeping(Request $r)
    {
        $p = $this->property();
        return view('app.housekeeping', ['tasks' => HousekeepingTask::with('room', 'assignee')->where('property_id', $p->id)->whereIn('status', ['pending', 'in_progress', 'inspection'])->orderBy('id')->get(), 'rooms' => Room::with('roomType')->where(['property_id' => $p->id, 'is_active' => true])->orderByRaw('length(number), number')->get(), 'staff' => $this->staff(), 'recent' => HousekeepingTask::with('room', 'assignee')->where('property_id', $p->id)->where('status', 'approved')->latest('id')->limit(10)->get()]);
    }

    public function newTask(Request $r, StayService $s)
    {
        $d = $r->validate(['room_id' => $this->mine(Room::class), 'kind' => 'required|in:stayover,deep clean,turndown,departure', 'assigned_to' => 'nullable|integer']);
        $room = Room::findOrFail($d['room_id']);
        if (in_array($room->status, ['ready', 'dirty'])) $t = $s->toHousekeeping($room, $d['kind']);
        else $t = HousekeepingTask::create(['property_id' => $room->property_id, 'room_id' => $room->id, 'kind' => $d['kind'], 'checklist' => [['item' => 'Make bed', 'done' => false], ['item' => 'Clean bathroom', 'done' => false], ['item' => 'Replace towels and toiletries', 'done' => false]]]);
        if (isset($this->staff()[$d['assigned_to'] ?? 0])) $t->update(['assigned_to' => $d['assigned_to']]);
        return $this->ok('Task created.');
    }

    public function task(Request $r, HousekeepingTask $task, string $action, HousekeepingService $svc)
    {
        match ($action) {
            'assign' => $task->update(['assigned_to' => isset($this->staff()[$r->input('assigned_to')]) ? $r->input('assigned_to') : null]),
            'start' => $svc->start($task),
            'finish' => $svc->finish($task, $r->input('done', [])),
            'pass', 'fail' => abort_unless($r->user()->allowed('housekeeping.approve'), 403) ?? $svc->inspect($task, $action === 'pass', $r->input('note')),
            default => abort(404),
        };
        return $this->ok('Room '.$task->room->number.' updated.');
    }

    // ---- Maintenance ----

    public function maintenance(Request $r)
    {
        $p = $this->property();
        return view('app.maintenance', ['rows' => MaintenanceRequest::with('room', 'asset', 'assignee')->where('property_id', $p->id)->when(! $r->all, fn ($q) => $q->where('status', '!=', 'approved'))->orderByRaw("field(severity,'critical','high','normal','low')")->latest('id')->paginate(25)->withQueryString(), 'rooms' => Room::where('property_id', $p->id)->orderByRaw('length(number), number')->get(), 'assets' => Asset::where('property_id', $p->id)->get(), 'staff' => $this->staff()]);
    }

    public function report(Request $r, HousekeepingService $svc)
    {
        $d = $r->validate(['title' => 'required|string|max:150', 'description' => 'nullable|string|max:2000', 'room_id' => $this->mine(Room::class, true), 'asset_id' => $this->mine(Asset::class, true), 'severity' => 'required|in:low,normal,high,critical', 'expected_days' => 'required|integer|min:1|max:365']);
        [$m, $conflicts] = $svc->report($d + ['property_id' => $this->property()->id]);
        $res = $this->ok("{$m->number} opened.");
        return $conflicts ? $res->with('error', 'The room is already sold on '.implode(', ', $conflicts).'. Move those guests to another room.') : $res;
    }

    public function work(Request $r, MaintenanceRequest $item, string $action, HousekeepingService $svc)
    {
        match ($action) {
            'assign' => $item->update(['assigned_to' => isset($this->staff()[$r->input('assigned_to')]) ? $r->input('assigned_to') : null, 'status' => $item->status === 'open' ? 'in_progress' : $item->status]),
            'resolve' => $svc->resolve($item, ($d = $r->validate(['resolution' => 'required|string|max:1000', 'cost' => 'nullable|numeric|min:0']))['resolution'], $d['cost'] ?? null),
            'approve' => abort_unless($r->user()->allowed('maintenance.approve'), 403) ?? $svc->approve($item),
            default => abort(404),
        };
        return $this->ok("{$item->number} updated.");
    }

    // ---- Guest requests ----

    public function requests(Request $r)
    {
        return view('app.requests', ['rows' => ServiceRequest::with('room', 'stay.guest', 'assignee', 'guestSession')->where('property_id', $this->property()->id)->when(! $r->all, fn ($q) => $q->whereIn('status', ['new', 'assigned', 'in_progress']))->when($r->department, fn ($q, $v) => $q->where('department', $v))->latest('id')->paginate(30)->withQueryString(), 'staff' => $this->staff()]);
    }

    public function requestUpdate(Request $r, ServiceRequest $item, AutomationService $auto)
    {
        $d = $r->validate(['status' => 'required|in:new,assigned,in_progress,completed,cancelled', 'assigned_to' => 'nullable|integer', 'staff_note' => 'nullable|string|max:190']);
        $item->update(['status' => $d['status'], 'assigned_to' => isset($this->staff()[$d['assigned_to'] ?? 0]) ? $d['assigned_to'] : $item->assigned_to, 'staff_note' => $d['staff_note'] ?? $item->staff_note, 'completed_at' => $d['status'] === 'completed' ? now() : null]);
        if ($item->stay) $auto->fire('service.updated', $item->stay->reservation, "svc:{$item->id}:{$item->status}");
        return $this->ok("{$item->reference} updated.");
    }

    /** Polled by the staff app for the bell. */
    public function pulse(Request $r)
    {
        $u = $r->user();
        $p = $this->property();
        $n = [];
        $add = function (string $perm, string $label, int $count, string $url) use (&$n, $u) { if ($count && $u->allowed($perm)) $n[] = compact('label', 'count', 'url'); };
        $add('services.view', 'guest requests waiting', $u->allowed('services.view') ? ServiceRequest::where(['property_id' => $p->id, 'status' => 'new'])->count() : 0, route('app.requests'));
        $add('pos.view', 'orders to prepare', $u->allowed('pos.view') ? \App\Models\PosOrder::where(['property_id' => $p->id, 'status' => 'sent'])->count() : 0, route('app.kitchen'));
        $add('housekeeping.approve', 'rooms to inspect', HousekeepingTask::where(['property_id' => $p->id, 'status' => 'inspection'])->count(), route('app.housekeeping'));
        $add('maintenance.approve', 'repairs to approve', MaintenanceRequest::where(['property_id' => $p->id, 'status' => 'resolved'])->count(), route('app.maintenance'));
        $add('refunds.approve', 'refunds to approve', \App\Models\RefundRequest::where('status', 'pending')->whereHas('payment')->count(), route('app.payments'));
        if ($u->allowed('inventory.view')) $add('inventory.view', 'items low in stock', \App\Services\InventoryService::lowStock()->count(), route('app.stock'));
        return response()->json(['items' => $n, 'total' => array_sum(array_column($n, 'count'))]);
    }

    // ---- Guests ----

    public function guest(Guest $guest)
    {
        return view('app.guest', ['g' => $guest->load('company'), 'tier' => LoyaltyService::tier($guest), 'reservations' => $guest->reservations()->with('property', 'folio.lines', 'folio.payments')->latest('arrival')->limit(30)->get(), 'messages' => $guest->messages()->latest('id')->limit(20)->get(), 'points' => $guest->loyalty()->latest('id')->limit(20)->get(), 'feedback' => $guest->feedback()->latest()->get()]);
    }

    /** The identity number is encrypted and each look is recorded. */
    public function identity(Request $r, Guest $guest)
    {
        if ($r->isMethod('post') && $r->filled('id_number')) {
            $guest->update($r->validate(['id_type' => 'required|in:passport,national_id,driving_licence,residence_permit', 'id_number' => 'required|string|max:60']));
            return $this->ok('Identity saved.');
        }
        Audit::log('identity.viewed', $guest);
        return back()->with('identity', $guest->id_number);
    }

    public function anonymize(Guest $guest)
    {
        if ($guest->stays()->where('status', 'active')->exists() || $guest->reservations()->whereIn('status', ['confirmed', 'hold', 'tentative'])->exists()) return back()->with('error', 'This guest has a current or future booking.');
        $guest->forceFill(['first_name' => 'Removed', 'last_name' => "Guest {$guest->id}", 'email' => null, 'phone' => null, 'nationality' => null, 'id_type' => null, 'id_number' => null, 'date_of_birth' => null, 'preferences' => null, 'notes' => null, 'marketing_consent' => false, 'messaging_opt_out' => true, 'anonymized_at' => now()])->save();
        MessageLog::where('guest_id', $guest->id)->update(['recipient' => 'removed', 'body' => 'removed', 'subject' => null]);
        return $this->ok('Personal data removed. Invoices and accounts are kept as the law requires.');
    }

    public function points(Request $r, Guest $guest, LoyaltyService $svc)
    {
        $d = $r->validate(['points' => 'required|integer|not_in:0|between:-1000000,1000000', 'reason' => 'required|string|max:120']);
        $svc->add($guest, (int) $d['points'], $d['reason']);
        return $this->ok('Points updated.');
    }

    public function feedback(Request $r) { return view('app.feedback', ['rows' => Feedback::with('guest', 'property', 'stay.room')->latest('id')->paginate(25)]); }

    public function respond(Request $r, Feedback $item)
    {
        $item->update($r->validate(['response' => 'required|string|max:1000']) + ['status' => 'closed']);
        return $this->ok('Response saved.');
    }

    public function messages(Request $r) { return view('app.messages', ['rows' => MessageLog::with('guest', 'reservation')->when($r->status, fn ($q, $v) => $q->where('status', $v))->latest('id')->paginate(30)->withQueryString()]); }

    public function sendMessage(Request $r, Guest $guest)
    {
        $d = $r->validate(['channel' => 'required|in:email,sms,whatsapp', 'subject' => 'nullable|string|max:190', 'body' => 'required|string|max:2000']);
        $to = $d['channel'] === 'email' ? $guest->email : $guest->phone;
        if (! $to) return back()->with('error', 'This guest has no '.($d['channel'] === 'email' ? 'email address' : 'phone number').'.');
        if ($guest->messaging_opt_out) return back()->with('error', 'This guest asked not to be messaged.');
        MessageLog::create($d + ['guest_id' => $guest->id, 'recipient' => $to, 'send_at' => now()]);
        return $this->ok('Message queued.');
    }

    public function retryMessage(MessageLog $item)
    {
        if (in_array($item->status, ['failed', 'skipped'])) $item->update(['status' => 'queued', 'attempts' => 0, 'send_at' => now()]);
        return $this->ok('Message queued again.');
    }
}
