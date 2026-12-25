<?php

namespace App\Http\Controllers;

use App\Models\CashierShift;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\PosOrder;
use App\Models\Stay;
use App\Services\ExpenseService;
use App\Services\PaymentService;
use App\Services\PosService;
use App\Support\Money;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function terminal(Request $r)
    {
        $p = $this->property();
        $outlets = Outlet::where(['property_id' => $p->id, 'is_active' => true])->get();
        $o = $outlets->firstWhere('id', (int) $r->outlet) ?? $outlets->first();
        return view('app.pos.terminal', ['p' => $p, 'outlets' => $outlets, 'o' => $o, 'items' => $o ? MenuItem::where(['outlet_id' => $o->id, 'is_available' => true])->orderBy('category')->orderBy('name')->get()->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'category' => $m->category, 'price' => (float) $m->price, 'mods' => array_map('floatval', PosService::modifiers($m))]) : [],
            'stays' => Stay::with('room', 'guest')->where(['property_id' => $p->id, 'status' => 'active'])->get(), 'open' => PosOrder::with('items', 'stay.room', 'outlet')->where(['property_id' => $p->id, 'settlement' => 'open'])->where('status', '!=', 'cancelled')->latest('id')->get(), 'shift' => app(PaymentService::class)->openShift()]);
    }

    public function store(Request $r, PosService $svc)
    {
        $d = $r->validate(['outlet_id' => $this->mine(Outlet::class), 'type' => 'required|in:dine_in,takeaway,room', 'table_name' => 'nullable|string|max:30', 'stay_id' => $this->mine(Stay::class, true), 'items' => 'required|array|min:1|max:100', 'items.*.menu_item_id' => 'required|integer', 'items.*.quantity' => 'required|integer|min:1|max:500', 'items.*.modifiers' => 'nullable|array', 'items.*.note' => 'nullable|string|max:120', 'discount' => 'nullable|numeric|min:0', 'tip' => 'nullable|numeric|min:0', 'settle' => 'nullable|in:cash,card,mobile,room', 'idempotency_key' => 'required|string|max:80']);
        if ((float) ($d['discount'] ?? 0) > 0) abort_unless($r->user()->allowed('pos.approve'), 403, 'Only a manager can give a discount.');
        $o = $svc->place(['outlet' => Outlet::findOrFail($d['outlet_id']), 'stay' => ! empty($d['stay_id']) ? Stay::find($d['stay_id']) : null] + $d);
        if (($d['settle'] ?? null) && $o->settlement === 'open') $d['settle'] === 'room' ? $svc->chargeToRoom($o) : $svc->pay($o, $d['settle']);
        return response()->json(['message' => "Order {$o->number} sent. ".($o->settlement === 'open' ? 'Not paid yet.' : 'Settled.'), 'total' => Money::format($o->total, $o->currency)]);
    }

    public function settle(Request $r, PosOrder $order, PosService $svc)
    {
        $m = $r->validate(['method' => 'required|in:cash,card,mobile,bank,room'])['method'];
        $m === 'room' ? $svc->chargeToRoom($order) : $svc->pay($order, $m, $r->input('ref'));
        return $this->ok("Order {$order->number} settled.");
    }

    public function status(Request $r, PosOrder $order, PosService $svc)
    {
        $to = $r->validate(['status' => 'required|in:preparing,ready,served,cancelled'])['status'];
        if ($to === 'cancelled') { if ($order->status !== 'sent') abort_unless($r->user()->allowed('pos.approve'), 403, 'Only a manager can cancel an order in preparation.'); $svc->cancel($order); } else $svc->advance($order, $to);
        return $this->ok("Order {$order->number}: $to.");
    }

    public function kitchen(Request $r)
    {
        return view('app.pos.kitchen', ['orders' => PosOrder::with('items', 'stay.room', 'outlet')->where('property_id', $this->property()->id)->whereIn('status', ['sent', 'preparing', 'ready'])->when($r->station, fn ($q, $v) => $q->whereHas('items', fn ($q) => $q->where('station', $v)))->orderBy('id')->get()]);
    }

    public function shift(Request $r, ExpenseService $svc)
    {
        if ($open = CashierShift::where('user_id', $r->user()->id)->whereNull('closed_at')->first()) {
            $svc->closeShift($open, $r->validate(['amount' => [...self::MONEY, 'typed']])['amount']);
            return $this->ok('Shift closed. Difference: '.Money::format($open->variance, \App\Support\Tenancy::current()->tenant()->currency).'.');
        }
        $svc->openShift($this->property()->id, $r->validate(['amount' => self::MONEY])['amount']);
        return $this->ok('Shift opened.');
    }
}
