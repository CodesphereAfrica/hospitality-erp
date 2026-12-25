<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\PurchaseOrder;
use App\Models\StockLevel;
use App\Models\StockMove;
use App\Models\SupplierInvoice;
use App\Models\Warehouse;
use App\Support\Money;
use App\Support\Sequence;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/** Moving weighted-average stock. Every movement is a row; levels are derived and locked together with it. */
class InventoryService
{
    public function __construct(private LedgerService $ledger, private FxService $fx, private PaymentService $payments) {}

    /** @param array $o unit_cost?, note?, department?, dedupe?, allow_negative?, offset? (ledger account key) */
    public function move(InventoryItem $item, Warehouse $wh, mixed $qty, string $kind, array $o = []): StockMove
    {
        return DB::transaction(function () use ($item, $wh, $qty, $kind, $o) {
            $item = InventoryItem::lockForUpdate()->findOrFail($item->id);
            if (! empty($o['dedupe']) && ($old = StockMove::where('dedupe_key', $o['dedupe'])->first())) return $old;
            if (Money::isZero($qty)) throw new DomainException('Quantity cannot be zero.');
            $lvl = StockLevel::firstOrCreate(['inventory_item_id' => $item->id, 'warehouse_id' => $wh->id]);
            $new = Money::add($lvl->quantity, $qty);
            $in = Money::cmp($qty, 0) > 0;
            if (! $in && Money::cmp($new, 0) < 0 && empty($o['allow_negative'])) throw new DomainException("Only ".(float) $lvl->quantity." {$item->unit} of {$item->name} in {$wh->name}.");
            $cost = $o['unit_cost'] ?? $item->average_cost;
            if ($in && isset($o['unit_cost'])) {
                $have = StockLevel::where('inventory_item_id', $item->id)->sum('quantity');
                $have = Money::cmp($have, 0) > 0 ? $have : '0';
                $item->update(['average_cost' => Money::div(Money::add(Money::mul($have, $item->average_cost), Money::mul($qty, $cost)), Money::add($have, $qty), 6)]);
            }
            $lvl->update(['quantity' => $new]);
            $m = StockMove::create(['inventory_item_id' => $item->id, 'warehouse_id' => $wh->id, 'quantity' => $qty, 'unit_cost' => $cost, 'kind' => $kind, 'department' => $o['department'] ?? null, 'note' => $o['note'] ?? null, 'created_by' => auth('web')->id(), 'dedupe_key' => $o['dedupe'] ?? null]);
            $offset = $o['offset'] ?? ['receipt' => 'grni', 'issue' => 'supplies', 'sale' => 'cost_of_sales', 'adjustment' => 'stock_variance', 'count' => 'stock_variance', 'opening' => 'equity'][$kind] ?? null;
            $value = Money::round(Money::mul($qty, $cost), Tenancy::current()->tenant()->currency);
            if ($offset && ! Money::isZero($value)) {
                $this->ledger->post(ucfirst($kind)." of {$item->name}", $wh->property->today()->toDateString(), [['account' => 'inventory', 'debit' => $value], ['account' => $offset, 'credit' => $value, 'department' => $o['department'] ?? null]], ['property_id' => $wh->property_id, 'source' => $m, 'dedupe' => "stock:{$m->id}"]);
            }
            return $m;
        }, 3);
    }

    public function transfer(InventoryItem $item, Warehouse $from, Warehouse $to, mixed $qty): void
    {
        if ($from->id === $to->id || Money::cmp($qty, 0) <= 0) throw new DomainException('Choose two different stores and a quantity above zero.');
        DB::transaction(function () use ($item, $from, $to, $qty) {
            $this->move($item, $from, Money::neg($qty), 'transfer', ['note' => "To {$to->name}"]);
            $this->move($item, $to, $qty, 'transfer', ['note' => "From {$from->name}"]);
        }, 3);
    }

    public function count(InventoryItem $item, Warehouse $wh, mixed $counted): ?StockMove
    {
        return DB::transaction(function () use ($item, $wh, $counted) {
            InventoryItem::lockForUpdate()->findOrFail($item->id);
            $have = StockLevel::where(['inventory_item_id' => $item->id, 'warehouse_id' => $wh->id])->value('quantity') ?? '0';
            $diff = Money::sub($counted, $have);
            return Money::isZero($diff) ? null : $this->move($item, $wh, $diff, 'count', ['note' => 'Counted '.(float) $counted]);
        }, 3);
    }

    public function order(array $d): PurchaseOrder
    {
        return DB::transaction(function () use ($d) {
            $total = '0';
            foreach ($d['lines'] as $l) $total = Money::add($total, Money::mul($l['quantity'], $l['unit_cost']));
            $po = PurchaseOrder::create(['supplier_id' => $d['supplier_id'], 'warehouse_id' => $d['warehouse_id'], 'currency' => $d['currency'], 'note' => $d['note'] ?? null, 'number' => Sequence::next('po', 'PO'), 'total' => Money::round($total, $d['currency']), 'created_by' => auth('web')->id()]);
            foreach ($d['lines'] as $l) $po->lines()->create(['inventory_item_id' => InventoryItem::findOrFail($l['inventory_item_id'])->id, 'quantity' => $l['quantity'], 'unit_cost' => $l['unit_cost']]);
            return $po;
        }, 3);
    }

    public function decideOrder(PurchaseOrder $po, bool $ok): void
    {
        if ($po->status !== 'requested') throw new DomainException('This request was already decided.');
        if ($ok && (int) $po->created_by === (int) auth('web')->id() && ! Tenancy::current()->tenant()->setting('allow_self_approval', false)) throw new DomainException('Someone other than the requester must approve a purchase.');
        $po->update(['status' => $ok ? 'approved' : 'rejected', 'approved_by' => auth('web')->id()]);
    }

    /** @param array<int,mixed> $received line id => quantity arriving now */
    public function receive(PurchaseOrder $po, array $received): void
    {
        DB::transaction(function () use ($po, $received) {
            $po = PurchaseOrder::lockForUpdate()->findOrFail($po->id);
            if (! in_array($po->status, ['approved', 'partial'])) throw new DomainException('Only an approved order can be received.');
            $grn = Sequence::next('grn', 'GRN');
            $any = false;
            foreach ($po->lines as $l) {
                $q = $received[$l->id] ?? 0;
                if (Money::cmp($q, 0) <= 0) continue;
                if (Money::cmp(Money::add($l->received, $q), $l->quantity) > 0) throw new DomainException("More {$l->inventoryItem->name} than was ordered.");
                [$cost] = [Money::mul($l->unit_cost, $this->fx->rate($po->currency, Tenancy::current()->tenant()->currency))];
                $this->move($l->inventoryItem, $po->warehouse, $q, 'receipt', ['unit_cost' => Money::div($cost, 1, 6), 'note' => "$grn / {$po->number}"]);
                $l->update(['received' => Money::add($l->received, $q)]);
                $any = true;
            }
            if (! $any) throw new DomainException('Enter at least one received quantity.');
            $po->update(['status' => $po->lines()->whereColumn('received', '<', 'quantity')->exists() ? 'partial' : 'received']);
        }, 3);
    }

    public function bill(array $d): SupplierInvoice
    {
        return DB::transaction(function () use ($d) {
            $base = Tenancy::current()->tenant()->currency;
            $rate = $this->fx->rate($d['currency'], $base, $d['invoice_date']);
            $si = SupplierInvoice::create($d + ['total' => Money::add($d['net'], $d['tax'] ?? 0), 'rate_to_base' => $rate]);
            $net = $this->fx->convert($si->net, $si->currency, $base, rate: $rate);
            $tax = $this->fx->convert($si->tax, $si->currency, $base, rate: $rate);
            $this->ledger->post("Supplier invoice {$si->number}, {$si->supplier->name}", $d['invoice_date'], [
                ['account' => $si->purchase_order_id ? 'grni' : 'supplies', 'debit' => $net], ['account' => 'vat_input', 'debit' => $tax],
                ['account' => 'payable', 'credit' => Money::add($net, $tax), 'currency' => $si->currency, 'currency_amount' => Money::neg($si->total)],
            ], ['source' => $si, 'dedupe' => "bill:{$si->id}"]);
            return $si;
        }, 3);
    }

    public function payBill(SupplierInvoice $si, mixed $amount, int $bankAccountId): void
    {
        DB::transaction(function () use ($si, $amount, $bankAccountId) {
            $si = SupplierInvoice::lockForUpdate()->findOrFail($si->id);
            $amount = Money::round($amount, $si->currency);
            $paid = Money::add($si->paid, $amount);
            if (Money::cmp($amount, 0) <= 0 || Money::cmp($paid, $si->total) > 0) throw new DomainException('The amount is more than what is owed.');
            $acct = $this->payments->accountFor('bank', $si->currency, $bankAccountId);
            $base = Tenancy::current()->tenant()->currency;
            $owed = $this->fx->convert($amount, $si->currency, $base, rate: $si->rate_to_base);
            [$out] = $this->fx->toBase($amount, $si->currency);
            $diff = Money::sub($out, $owed);
            $this->ledger->post("Payment of {$si->number}, {$si->supplier->name}", now()->toDateString(), [
                ['account' => 'payable', 'debit' => $owed, 'currency' => $si->currency, 'currency_amount' => $amount], ['account' => $acct->account_id, 'credit' => $out, 'currency' => $si->currency, 'currency_amount' => Money::neg($amount)],
                Money::cmp($diff, 0) >= 0 ? ['account' => 'fx_loss', 'debit' => $diff] : ['account' => 'fx_gain', 'credit' => Money::neg($diff)],
            ], ['source' => $si, 'dedupe' => "billpay:{$si->id}:$paid"]);
            $si->update(['paid' => $paid, 'status' => Money::cmp($paid, $si->total) === 0 ? 'paid' : 'partial']);
        }, 3);
    }

    public static function lowStock()
    {
        return InventoryItem::where('is_active', true)->where('reorder_level', '>', 0)->withSum('levels as on_hand', 'quantity')->get()->filter(fn ($i) => Money::cmp($i->on_hand ?? 0, $i->reorder_level) <= 0)->values();
    }
}
