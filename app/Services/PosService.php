<?php

namespace App\Services;

use App\Models\GuestSession;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PosOrder;
use App\Models\Stay;
use App\Support\Money;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

class PosService
{
    public function __construct(private TaxService $tax, private FolioService $folios, private InventoryService $inventory, private FxService $fx, private LedgerService $ledger, private PaymentService $payments, private InvoiceService $invoices) {}

    public static function modifiers(MenuItem $m): array
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', (string) $m->modifiers))) as $x) {
            [$n, $p] = array_pad(explode('=', $x, 2), 2, '0');
            $out[trim($n)] = is_numeric(trim($p)) ? trim($p) : '0';
        }
        return $out;
    }

    /** @param array $d outlet (Outlet), type, items[{menu_item_id, quantity, modifiers[], note}], stay?, session?, table_name?, discount?, tip?, idempotency_key? */
    public function place(array $d): PosOrder
    {
        /** @var Outlet $outlet */
        $outlet = $d['outlet'];
        if (! empty($d['idempotency_key']) && ($old = PosOrder::where('idempotency_key', $d['idempotency_key'])->first())) return $old;
        if (! $outlet->is_active) throw new DomainException('This outlet is closed.');
        $cur = $outlet->property->currency;
        if (($d['stay'] ?? null) && ($d['stay']->status !== 'active' || $d['stay']->property_id !== $outlet->property_id)) throw new DomainException('That guest is not in house.');
        return DB::transaction(function () use ($d, $outlet, $cur) {
            $rows = [];
            $sub = '0';
            foreach ($d['items'] as $i) {
                $qty = (int) $i['quantity'];
                if ($qty < 1) continue;
                $m = MenuItem::where('outlet_id', $outlet->id)->findOrFail($i['menu_item_id']);
                if (! $m->is_available) throw new DomainException("{$m->name} is not available.");
                $mods = array_intersect_key(self::modifiers($m), array_flip($i['modifiers'] ?? []));
                $price = Money::add($m->price, ...array_values($mods));
                $sub = Money::add($sub, Money::mul($price, $qty));
                $rows[] = ['menu_item_id' => $m->id, 'name' => $m->name, 'quantity' => $qty, 'unit_price' => $price, 'modifiers' => implode(', ', array_keys($mods)) ?: null, 'note' => $i['note'] ?? null, 'station' => $m->station];
            }
            if (! $rows) throw new DomainException('Add at least one item.');
            $sub = Money::round($sub, $cur);
            $disc = Money::round($d['discount'] ?? 0, $cur);
            if (Money::cmp($disc, 0) < 0 || Money::cmp($disc, $sub) > 0) throw new DomainException('The discount cannot exceed the order.');
            $after = Money::sub($sub, $disc);
            $svc = Money::round(Money::pct($after, $outlet->service_charge_percent), $cur);
            if (($d['type'] ?? '') === 'room') $svc = Money::add($svc, $outlet->room_delivery_fee);
            $s = $this->tax->split(Money::add($after, $svc), $cur, 'fnb');
            $tip = Money::round($d['tip'] ?? 0, $cur);
            $o = PosOrder::create(['property_id' => $outlet->property_id, 'outlet_id' => $outlet->id, 'stay_id' => $d['stay']->id ?? null, 'guest_session_id' => $d['session']->id ?? null, 'number' => Sequence::next('order', 'OR'), 'type' => $d['type'] ?? 'dine_in', 'table_name' => $d['table_name'] ?? null,
                'currency' => $cur, 'subtotal' => $sub, 'discount' => $disc, 'service_charge' => $svc, 'net' => $s['net'], 'tax' => $s['tax'], 'taxes' => $s['taxes'], 'tip' => $tip, 'total' => Money::add($s['gross'], $tip), 'note' => $d['note'] ?? null, 'created_by' => auth('web')->id(), 'idempotency_key' => $d['idempotency_key'] ?? null]);
            foreach ($rows as $r) $o->items()->create($r);
            $this->stock($o, -1);
            return $o;
        }, 3);
    }

    /** Ingredients leave stock once per order; cancelling before preparation puts them back once. */
    private function stock(PosOrder $o, int $sign): void
    {
        if (! $o->outlet->warehouse) return;
        $need = [];
        foreach ($o->items()->with('menuItem.ingredients.inventoryItem')->get() as $i) foreach ($i->menuItem->ingredients as $g) {
            $need[$g->inventory_item_id] ??= [$g->inventoryItem, '0'];
            $need[$g->inventory_item_id][1] = Money::add($need[$g->inventory_item_id][1], Money::mul($g->quantity, $i->quantity));
        }
        ksort($need);
        foreach ($need as $id => [$item, $q]) $this->inventory->move($item, $o->outlet->warehouse, $sign < 0 ? Money::neg($q) : $q, 'sale', ['allow_negative' => true, 'department' => $o->outlet->name, 'note' => "Order {$o->number}", 'dedupe' => "pos:{$o->id}:$id:".($sign < 0 ? 'out' : 'back')]);
    }

    public function advance(PosOrder $o, string $to): void
    {
        $flow = ['sent' => 0, 'preparing' => 1, 'ready' => 2, 'served' => 3];
        if (! isset($flow[$to], $flow[$o->status]) || $flow[$to] <= $flow[$o->status]) throw new DomainException('That status change is not possible.');
        $o->update(['status' => $to]);
    }

    public function chargeToRoom(PosOrder $o): void
    {
        DB::transaction(function () use ($o) {
            $o = PosOrder::lockForUpdate()->findOrFail($o->id);
            if ($o->settlement !== 'open' || $o->status === 'cancelled') throw new DomainException('This order is already settled.');
            $stay = $o->stay ? Stay::lockForUpdate()->find($o->stay_id) : null;
            if (! $stay || $stay->status !== 'active') throw new DomainException('Only a guest in house can charge to the room.');
            $amount = $this->fx->convert(Money::add($o->net, $o->tax), $o->currency, $stay->folio->currency);
            $this->folios->charge($stay->folio, 'fnb', "{$o->outlet->name}, order {$o->number}", $amount, dedupe: "pos:{$o->id}", inclusive: true, department: $o->outlet->name);
            $o->update(['settlement' => 'room', 'tip' => 0, 'total' => Money::add($o->net, $o->tax)]);
        }, 3);
        $o->refresh();
    }

    public function pay(PosOrder $o, string $method, ?string $ref = null): Payment
    {
        $p = DB::transaction(function () use ($o, $method, $ref) {
            $o = PosOrder::lockForUpdate()->findOrFail($o->id);
            if ($o->settlement !== 'open' || $o->status === 'cancelled') throw new DomainException('This order is already settled.');
            $acct = $this->payments->accountFor($method, $o->currency);
            [$base, $rate] = $this->fx->toBase($o->total, $o->currency);
            $p = Payment::create(['property_id' => $o->property_id, 'number' => Sequence::next('payment', Sequence::prefix('receipt', 'RC')), 'kind' => 'payment', 'method' => $method, 'currency' => $o->currency, 'amount' => $o->total, 'base_amount' => $base, 'folio_amount' => 0, 'rate_to_base' => $rate, 'account_id' => $acct->id, 'external_ref' => $ref,
                'cashier_shift_id' => $method === 'cash' ? $this->payments->openShift()?->id : null, 'note' => "Order {$o->number}", 'received_by' => auth('web')->id(), 'received_at' => now(), 'idempotency_key' => "pos:{$o->id}"]);
            $b = fn ($v) => $this->fx->convert($v, $o->currency, \App\Support\Tenancy::current()->tenant()->currency, rate: $rate);
            $rows = [['account' => $acct->account_id, 'debit' => $base, 'currency' => $o->currency, 'currency_amount' => $o->total]];
            foreach ($o->taxes ?? [] as $t) $rows[] = ['account' => 'tax_payable', 'credit' => $b($t['amount']), 'memo' => $t['code']];
            $rows[] = ['account' => 'tips_payable', 'credit' => $b($o->tip)];
            $rows[] = ['account' => 'rev_fnb', 'credit' => Money::sub($base, Money::sum(array_slice($rows, 1), 'credit')), 'department' => $o->outlet->name]; // remainder keeps the entry balanced after conversion
            $this->ledger->post("{$o->outlet->name}, order {$o->number}", $o->property->today()->toDateString(), $rows, ['property_id' => $o->property_id, 'source' => $p, 'dedupe' => "payment:{$p->id}"]);
            $o->update(['settlement' => 'paid', 'payment_id' => $p->id]);
            $this->invoices->forOrder($o);
            return $p;
        }, 3);
        $o->refresh();
        return $p;
    }

    public function cancel(PosOrder $o): void
    {
        DB::transaction(function () use ($o) {
            $o = PosOrder::lockForUpdate()->findOrFail($o->id);
            if ($o->settlement !== 'open') throw new DomainException('Refund a settled order instead of cancelling it.');
            if ($o->status === 'cancelled') return;
            if ($o->status === 'sent') $this->stock($o, 1); // once cooking started the ingredients are gone
            $o->update(['status' => 'cancelled']);
        }, 3);
        $o->refresh();
    }
}
