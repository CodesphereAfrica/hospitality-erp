<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Membership;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Services\DomainException;
use App\Services\SubscriptionService;
use App\Services\TenantFiles;
use App\Support\Resources;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ResourceController extends Controller
{
    private function def(Request $r, string $key, bool $write = false): array
    {
        $d = Resources::get($key);
        abort_unless($r->user()->allowed($write ? ($d['write'] ?? $d['perm'].'.manage') : $d['perm'].'.view'), 403);
        if ($d['feature'] && ! app(SubscriptionService::class)->has($d['feature'])) throw new DomainException($d['title'].' is not part of your current plan. Upgrade under Subscription.');
        return $d;
    }

    public function index(Request $r, string $key)
    {
        $d = $this->def($r, $key);
        $q = $d['model']::with($d['with']);
        if ($r->q && $d['search']) $q->where(fn ($q) => array_map(fn ($c) => $q->orWhere($c, 'like', '%'.$r->q.'%'), $d['search']));
        foreach ($d['filters'] as $f => $o) if (isset($o[$r->input($f)])) $q->where($f, $r->input($f));
        $o = $d['order'] ?? '-id';
        $q->orderBy(ltrim($o, '-'), $o[0] === '-' ? 'desc' : 'asc');
        return view('app.resource.index', ['d' => $d, 'rows' => $q->paginate(25)->withQueryString(), 'canWrite' => $r->user()->allowed($d['write'] ?? $d['perm'].'.manage')]);
    }

    public function form(Request $r, string $key, ?int $id = null)
    {
        $d = $this->def($r, $key, true);
        if ($id && ($d['edit'] ?? true) === false) abort(404);
        return view('app.resource.form', ['d' => $d, 'row' => $id ? $d['model']::findOrFail($id) : new $d['model'], 'options' => $this->options($d)]);
    }

    private function options(array $d): array
    {
        $out = [];
        foreach ($d['fields'] as $f => [$label, $type]) $out[$f] = match (true) {
            is_array($type) => $type,
            $type === 'currency' => array_combine($c = Tenancy::current()->tenant()->currencies(), $c),
            $type === 'timezone' => array_combine($z = timezone_identifiers_list(), $z),
            $type === 'member' => Membership::with('user')->get()->pluck('user.name', 'user_id')->all(),
            str_starts_with($type, 'ref:') => (function () use ($type) {
                [, $m, $cols] = explode(':', $type);
                $cols = explode('+', $cols);
                return ("App\\Models\\$m")::orderBy($cols[0])->get()->mapWithKeys(fn ($x) => [$x->id => implode(' ', array_map(fn ($c) => $x->$c, $cols)).(isset($x->property_id) && $m !== 'Property' && \App\Models\Property::count() > 1 ? ' ('.$x->property?->code.')' : '')])->all();
            })(),
            default => null,
        };
        return $out;
    }

    public function save(Request $r, string $key, ?int $id = null)
    {
        $d = $this->def($r, $key, true);
        if ($id && ($d['edit'] ?? true) === false) abort(404);
        $row = $id ? $d['model']::findOrFail($id) : new $d['model'];
        $opts = $this->options($d);
        $rules = [];
        $locked = $id ? ($d['locked'] ?? []) : [];
        foreach ($d['fields'] as $f => [$label, $type, $rule]) {
            if (in_array($f, $locked)) continue;
            $rules[$f] = $type === 'bool' ? ['nullable'] : explode('|', $rule);
            if (str_contains($rule, '|regex:')) { [$a, $b] = explode('|regex:', $rule, 2); $rules[$f] = [...explode('|', $a), "regex:$b"]; }
            if ($opts[$f] !== null) $rules[$f][] = Rule::in(array_keys($opts[$f])); // options come from this tenant only
            if ($type === 'weekdays') $rules["$f.*"] = 'integer|between:1,7';
        }
        $in = $r->all();
        foreach ($d['fields'] as $f => [$label, $type]) if ($type === 'time' && isset($in[$f])) $r->merge([$f => substr($in[$f], 0, 5)]);
        $v = $r->validate($rules, [], array_map(fn ($x) => strtolower($x[0]), $d['fields']));
        foreach ($d['fields'] as $f => [$label, $type]) {
            if (in_array($f, $locked)) continue;
            if ($type === 'bool') $v[$f] = $r->boolean($f);
            if (is_string($type) && str_starts_with($type, 'logo:')) {
                if ($r->hasFile($f)) $v[$f] = TenantFiles::put($r->file($f), substr($type, 5)); elseif ($r->boolean("remove_$f")) $v[$f] = null; else unset($v[$f]);
            }
            if (is_string($type) && str_starts_with($type, 'file:')) { if ($r->hasFile($f)) $v[$f] = TenantFiles::put($r->file($f), substr($type, 5)); else unset($v[$f]); }
            if ($type === 'weekdays') $v[$f] = array_map('intval', $v[$f] ?? []) ?: null;
            if (in_array($f, ['bank_account_number', 'national_id', 'wifi_password'], true) && $id && blank($v[$f] ?? null) && $f !== 'wifi_password') unset($v[$f]); // left blank = unchanged
        }
        if ($key === 'properties' && blank($v['slug'] ?? null)) {
            $base = $row->slug ?: (\Illuminate\Support\Str::slug($v['name']) ?: 'property');
            for ($s = $base, $n = 2; \App\Models\Property::withoutGlobalScopes()->where('tenant_id', Tenancy::current()->id())->where('slug', $s)->where('id', '!=', $row->id ?? 0)->exists(); $n++) $s = "$base-$n";
            $v['slug'] = $s;
        }
        $this->guard($key, $row, $v);
        if (! $id && $d['limit']) app(SubscriptionService::class)->assertLimit($d['limit']);
        if ($key === 'rate-rules') $v = ['created_by' => $r->user()->id, 'status' => 'pending', 'approved_by' => null] + $v;
        if ($key === 'exchange-rates') $v['created_by'] = $r->user()->id;
        $row->fill($v)->save();
        return $this->ok(ucfirst($d['one']).' saved.', route('app.resource', $key));
    }

    /** Rules that involve more than one field or record. */
    private function guard(string $key, $row, array $v): void
    {
        if ($key === 'rooms') {
            $t = RoomType::findOrFail($v['room_type_id']);
            if ($t->property_id != $v['property_id']) throw new DomainException('That room type belongs to another property.');
            if ($row->exists && $row->room_type_id != $t->id && RoomNight::where('room_id', $row->id)->where('night', '>=', now()->toDateString())->exists()) throw new DomainException('Move this room\'s upcoming bookings before changing its type.');
            if ($row->exists && $row->is_active && ! $v['is_active'] && RoomNight::where('room_id', $row->id)->where('night', '>=', now()->toDateString())->exists()) throw new DomainException('This room has upcoming bookings. Move them before deactivating it.');
            if ($row->exists && ! $row->is_active && $v['is_active']) app(SubscriptionService::class)->assertLimit('rooms');
        }
        if (in_array($key, ['rate-plans', 'rate-rules'], true) && $v['adjust_type'] === 'set' && (float) $v['adjust_value'] <= 0) throw new DomainException('Enter the price per night. Zero would give the room away.');
        if ($key === 'room-types' && $row->exists && $row->property_id != $v['property_id']) throw new DomainException('A room type cannot change property.');
        if ($key === 'bank-accounts' && ! $row->exists && Account::findOrFail($v['account_id'])->type !== 'asset') throw new DomainException('Choose an asset account.');
        if ($key === 'properties' && $row->exists && $row->currency !== $v['currency'] && \App\Models\Reservation::where('property_id', $row->id)->exists()) throw new DomainException('The currency cannot change once the property has reservations.');
    }

    public function destroy(Request $r, string $key, int $id)
    {
        $d = $this->def($r, $key, true);
        abort_unless($d['delete'], 404);
        $d['model']::findOrFail($id)->delete();
        return $this->ok(ucfirst($d['one']).' deleted.');
    }

    public function qrSheet(Request $r)
    {
        abort_unless($r->user()->allowed('rooms.manage'), 403);
        $p = $this->property();
        return view('app.qr', ['p' => $p, 'rooms' => Room::where(['property_id' => $p->id, 'is_active' => true])->orderByRaw('length(number), number')->get()]);
    }

    public function newQr(Room $room) { $room->update(['qr_token' => \Illuminate\Support\Str::random(40)]); return $this->ok("Room {$room->number} has a new code. Print and replace the old one."); }

    public function approveRate(Request $r, \App\Models\RateRule $rule)
    {
        if ((int) $rule->created_by === (int) $r->user()->id && ! Tenancy::current()->tenant()->setting('allow_self_approval', false)) throw new DomainException('Someone other than the author must approve a pricing rule.');
        $rule->update(['status' => $r->input('decision') === 'approve' ? 'approved' : 'rejected', 'approved_by' => $r->user()->id]);
        return $this->ok('Pricing rule '.$rule->status.'.');
    }
}
