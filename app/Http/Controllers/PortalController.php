<?php

namespace App\Http\Controllers;

use App\Models\Feedback;
use App\Models\GuestSession;
use App\Models\MaintenanceRequest;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\PosOrder;
use App\Models\Room;
use App\Models\ServiceRequest;
use App\Models\Stay;
use App\Models\Tenant;
use App\Services\DomainException;
use App\Services\HousekeepingService;
use App\Services\Payments\GatewayFactory;
use App\Services\PosService;
use App\Services\SubscriptionService;
use App\Support\Sequence;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** What a guest sees after scanning the code in the room. The code finds the room; the PIN proves the stay. */
class PortalController extends Controller
{
    /** category => [label, department] */
    public const SERVICES = ['housekeeping' => ['Clean my room', 'Housekeeping'], 'towels' => ['Fresh towels', 'Housekeeping'], 'bedding' => ['Extra pillows or blankets', 'Housekeeping'], 'toiletries' => ['Toiletries', 'Housekeeping'], 'laundry' => ['Laundry pick-up', 'Housekeeping'], 'maintenance' => ['Something is broken', 'Maintenance'], 'reception' => ['Help from reception', 'Front Office'], 'transport' => ['Transport', 'Front Office'], 'airport' => ['Airport transfer', 'Front Office'], 'wakeup' => ['Wake-up call', 'Front Office'], 'late_checkout' => ['Late check-out', 'Front Office']];

    private function room(string $qr): Room
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{40}$/', $qr), 404);
        $room = Tenancy::current()->unscoped(fn () => Room::where('qr_token', $qr)->first()) ?? abort(404);
        $t = Tenant::with('subscription.plan')->where('is_blocked', false)->findOrFail($room->tenant_id);
        Tenancy::current()->set($t);
        abort_unless(app(SubscriptionService::class)->has('guest_portal') && $t->subscription->allowsWrites(), 404);
        app()->setLocale(session('site_locale', $t->locale));
        return Room::with('property')->findOrFail($room->id);
    }

    /** Valid only while this exact stay is active in this exact room. */
    private function session(Request $r, Room $room): ?GuestSession
    {
        $tok = $r->cookie('guest_stay');
        if (! $tok) return null;
        return GuestSession::with('stay.guest', 'stay.folio')->where('token_hash', hash('sha256', $tok))->whereNull('revoked_at')->whereHas('stay', fn ($q) => $q->where(['room_id' => $room->id, 'status' => 'active'])->where('expires_at', '>', now()))->first();
    }

    private function need(Request $r, Room $room): GuestSession
    {
        $s = $this->session($r, $room) ?? abort(redirect()->route('portal', $room->qr_token)->with('error', __('Your session has ended. Enter your PIN again or ask reception.')));
        $s->update(['last_seen_at' => now()]);
        return $s;
    }

    public function show(Request $r, string $qr)
    {
        $room = $this->room($qr);
        $s = $this->session($r, $room);
        if (! $s) return view('portal.enter', ['room' => $room]);
        $outlets = app(SubscriptionService::class)->has('pos') ? Outlet::where(['property_id' => $room->property_id, 'is_active' => true, 'guest_ordering' => true])->get() : collect();
        return view('portal.home', ['room' => $room, 's' => $s, 'stay' => $s->stay, 'p' => $room->property, 'services' => self::SERVICES, 'outlets' => $outlets, 'folio' => $s->stay->folio->load('lines', 'payments'),
            'menu' => MenuItem::whereIn('outlet_id', $outlets->pluck('id'))->where('is_available', true)->orderBy('category')->get()->map(fn ($m) => ['id' => $m->id, 'outlet' => $m->outlet_id, 'name' => $m->name, 'category' => $m->category, 'description' => $m->description, 'price' => (float) $m->price, 'mods' => array_map('floatval', PosService::modifiers($m))]),
            'requests' => ServiceRequest::where('stay_id', $s->stay_id)->latest('id')->limit(15)->get(), 'orders' => PosOrder::with('items')->where('stay_id', $s->stay_id)->latest('id')->limit(15)->get()]);
    }

    public function enter(Request $r, string $qr)
    {
        $room = $this->room($qr);
        $d = $r->validate(['pin' => 'required|digits:6', 'name' => 'required|string|max:60']);
        $keys = ["pin:room:{$room->id}" => 20, 'pin:ip:'.$r->ip().":{$room->id}" => 5];
        foreach ($keys as $k => $max) if (RateLimiter::tooManyAttempts($k, $max)) throw new DomainException(__('Too many attempts. Please ask reception.'));
        $stay = Stay::where(['room_id' => $room->id, 'status' => 'active'])->where('expires_at', '>', now())->first();
        if (! $stay || ! hash_equals((string) $stay->pin, $d['pin'])) {
            foreach ($keys as $k => $max) RateLimiter::hit($k, 900);
            throw new DomainException(__('That PIN does not match this room.'));
        }
        $tok = Str::random(60);
        GuestSession::create(['stay_id' => $stay->id, 'name' => $d['name'], 'token_hash' => hash('sha256', $tok), 'last_seen_at' => now()]);
        return redirect()->route('portal', $qr)->withCookie(cookie('guest_stay', $tok, 60 * 24 * 60, "/room/$qr", null, $r->isSecure(), true, false, 'lax'));
    }

    public function request(Request $r, string $qr, HousekeepingService $hk)
    {
        $room = $this->room($qr);
        $s = $this->need($r, $room);
        $d = $r->validate(['category' => ['required', \Illuminate\Validation\Rule::in(array_keys(self::SERVICES))], 'details' => 'nullable|string|max:500']);
        if (ServiceRequest::where('guest_session_id', $s->id)->where('created_at', '>', now()->subHour())->count() >= 20) throw new DomainException(__('Too many requests. Please call reception.'));
        $q = DB::transaction(fn () => ServiceRequest::create(['property_id' => $room->property_id, 'room_id' => $room->id, 'stay_id' => $s->stay_id, 'guest_session_id' => $s->id, 'reference' => Sequence::next('service', 'SR'), 'category' => $d['category'], 'department' => self::SERVICES[$d['category']][1], 'details' => $d['details'] ?? null]));
        if ($d['category'] === 'maintenance') $hk->report(['property_id' => $room->property_id, 'room_id' => $room->id, 'title' => 'Guest report '.$q->reference, 'description' => $d['details'] ?? null, 'severity' => 'normal']);
        return back()->with('ok', __('We have your request.').' '.$q->reference);
    }

    public function order(Request $r, string $qr, PosService $pos)
    {
        $room = $this->room($qr);
        $s = $this->need($r, $room);
        $d = $r->validate(['outlet_id' => 'required|integer', 'items' => 'required|array|min:1|max:30', 'items.*.menu_item_id' => 'required|integer', 'items.*.quantity' => 'required|integer|min:1|max:20', 'items.*.modifiers' => 'nullable|array', 'items.*.note' => 'nullable|string|max:120', 'note' => 'nullable|string|max:190', 'idempotency_key' => 'required|string|max:60']);
        $o = Outlet::where(['property_id' => $room->property_id, 'is_active' => true, 'guest_ordering' => true])->findOrFail($d['outlet_id']);
        $order = $pos->place(['outlet' => $o, 'type' => 'room', 'stay' => $s->stay, 'session' => $s, 'items' => $d['items'], 'note' => $d['note'] ?? null, 'idempotency_key' => "g{$s->id}:{$d['idempotency_key']}"]);
        if ($order->settlement === 'open') $pos->chargeToRoom($order);
        return response()->json(['message' => __('Order sent to the kitchen.').' '.$order->number]);
    }

    public function feedback(Request $r, string $qr)
    {
        $s = $this->need($r, $this->room($qr));
        $d = $r->validate(['kind' => 'required|in:feedback,complaint', 'rating' => 'nullable|required_if:kind,feedback|integer|between:1,5', 'comments' => 'required_if:kind,complaint|nullable|string|max:2000']);
        Feedback::create($d + ['property_id' => $s->stay->property_id, 'guest_id' => $s->stay->guest_id, 'stay_id' => $s->stay_id]);
        return back()->with('ok', __('Thank you for your feedback.'));
    }

    public function leave(Request $r, string $qr)
    {
        $room = $this->room($qr);
        $this->session($r, $room)?->update(['revoked_at' => now()]);
        return redirect()->route('portal', $qr);
    }
}
