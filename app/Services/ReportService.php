<?php

namespace App\Services;

use App\Models\BankLine;
use App\Models\Employee;
use App\Models\Feedback;
use App\Models\FiscalDocument;
use App\Models\Folio;
use App\Models\FolioLine;
use App\Models\Guest;
use App\Models\HousekeepingTask;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\MaintenanceRequest;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\PurchaseOrder;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\Stay;
use App\Support\Money;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Every figure comes from recorded transactions. Tenant and property scopes apply automatically through the models. */
class ReportService
{
    /** key => [title, permission needed besides reports.view, category] */
    public const LIST = [
        'reservations' => ['Reservations', 'reservations.view', 'Front office'], 'occupancy' => ['Occupancy, ADR and RevPAR by day', 'reservations.view', 'Front office'], 'sources' => ['Booking channels', 'reservations.view', 'Front office'], 'cancellations' => ['Cancellations and no-shows', 'reservations.view', 'Front office'],
        'guests' => ['Guest history', 'guests.view', 'Guests'], 'loyalty' => ['Loyalty balances', 'loyalty.view', 'Guests'], 'feedback' => ['Guest feedback', 'guests.view', 'Guests'],
        'revenue' => ['Revenue by department', 'accounting.view', 'Finance'], 'payments' => ['Payments received', 'payments.view', 'Finance'], 'outstanding' => ['Outstanding balances', 'payments.view', 'Finance'], 'taxes' => ['Sales taxes collected', 'accounting.view', 'Finance'], 'invoices' => ['Invoices and fiscal status', 'invoices.view', 'Finance'], 'trial_balance' => ['Trial balance', 'accounting.view', 'Finance'], 'budget' => ['Budget against actual', 'accounting.view', 'Finance'],
        'rooms' => ['Revenue by room', 'rooms.view', 'Rooms'], 'housekeeping' => ['Housekeeping performance', 'housekeeping.view', 'Rooms'], 'maintenance' => ['Maintenance work', 'maintenance.view', 'Rooms'],
        'stock' => ['Stock valuation', 'inventory.view', 'Stock'], 'purchases' => ['Purchase orders', 'procurement.view', 'Stock'], 'menu' => ['Menu item sales', 'pos.view', 'Stock'],
        'payroll' => ['Payroll and contributions', 'payroll.view', 'People'],
    ];

    /** @return array{title:string,columns:array<string,array{0:string,1:string}>,rows:array,currency:string} column types: text, date, int, money, pct */
    public function run(string $key, array $f): array
    {
        abort_unless(isset(self::LIST[$key]), 404);
        $f += ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString(), 'property_id' => null, 'room_type_id' => null, 'currency' => null];
        [$cols, $rows] = $this->$key($f);
        return ['title' => self::LIST[$key][0], 'columns' => $cols, 'rows' => $rows, 'currency' => Tenancy::current()->tenant()->currency, 'filters' => $f];
    }

    private function res(array $f) { return Reservation::with('guest', 'property')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->when($f['currency'], fn ($q, $v) => $q->where('currency', $v))->when($f['room_type_id'], fn ($q, $v) => $q->whereHas('rooms', fn ($q) => $q->where('room_type_id', $v))); }

    private function reservations(array $f): array
    {
        return [['reference' => ['Reference', 'text'], 'guest' => ['Guest', 'text'], 'property' => ['Property', 'text'], 'arrival' => ['Arrival', 'date'], 'departure' => ['Departure', 'date'], 'nights' => ['Nights', 'int'], 'source' => ['Source', 'text'], 'status' => ['Status', 'text'], 'currency' => ['Currency', 'text'], 'total' => ['Total', 'money']],
            $this->res($f)->whereBetween('arrival', [$f['from'], $f['to']])->orderBy('arrival')->get()->map(fn ($r) => ['reference' => $r->reference, 'guest' => $r->guest->name, 'property' => $r->property->name, 'arrival' => $r->arrival->toDateString(), 'departure' => $r->departure->toDateString(), 'nights' => $r->nights, 'source' => $r->source, 'status' => $r->status, 'currency' => $r->currency, 'total' => $r->total])->all()];
    }

    public function revenueByDay(string $from, string $to, ?int $property, string $key = 'rev_accommodation'): array
    {
        return JournalLine::whereHas('account', fn ($q) => $q->where('key', $key))->join('journal_entries as e', 'e.id', '=', 'journal_lines.journal_entry_id')->whereBetween('e.entry_date', [$from, $to])
            ->when($property, fn ($q) => $q->where('e.property_id', $property))->when(Tenancy::current()->propertyIds(), fn ($q, $ids) => $q->whereIn('e.property_id', $ids))
            ->groupBy('e.entry_date')->selectRaw('e.entry_date d, sum(credit)-sum(debit) v')->pluck('v', 'd')->mapWithKeys(fn ($v, $d) => [substr($d, 0, 10) => $v])->all();
    }

    public function daily(string $from, string $to, ?int $property = null): array
    {
        $rooms = Room::where('is_active', true)->when($property, fn ($q) => $q->where('property_id', $property))->count();
        $rev = $this->revenueByDay($from, $to, $property);
        $bars = ReservationRoom::whereIn('status', ['booked', 'in_house', 'departed'])->when($property, fn ($q) => $q->where('property_id', $property))->where('arrival', '<=', $to)->where('departure', '>', $from)->get(['arrival', 'departure']);
        $cur = Tenancy::current()->tenant()->currency;
        $out = [];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            $k = $d->toDateString();
            $sold = $bars->filter(fn ($b) => $b->arrival->toDateString() <= $k && $b->departure->toDateString() > $k)->count();
            $r = $rev[$k] ?? '0';
            $out[] = ['date' => $k, 'rooms' => $rooms, 'sold' => $sold, 'occupancy' => $rooms ? round($sold / $rooms * 100, 1) : 0, 'revenue' => $r, 'adr' => $sold ? Money::round(Money::div($r, $sold), $cur) : '0', 'revpar' => $rooms ? Money::round(Money::div($r, $rooms), $cur) : '0'];
        }
        return $out;
    }

    private function occupancy(array $f): array
    {
        return [['date' => ['Date', 'date'], 'rooms' => ['Rooms', 'int'], 'sold' => ['Sold', 'int'], 'occupancy' => ['Occupancy %', 'pct'], 'revenue' => ['Room revenue', 'money'], 'adr' => ['ADR', 'money'], 'revpar' => ['RevPAR', 'money']], $this->daily($f['from'], $f['to'], $f['property_id'] ? (int) $f['property_id'] : null)];
    }

    private function sources(array $f): array
    {
        $fx = app(FxService::class);
        $rows = $this->res($f)->whereBetween('arrival', [$f['from'], $f['to']])->get()->groupBy('source')->map(fn ($g, $s) => ['source' => $s, 'bookings' => $g->count(), 'nights' => $g->sum('nights'), 'cancelled' => $g->whereIn('status', ['cancelled', 'no_show'])->count(), 'value' => $g->whereNotIn('status', ['cancelled', 'no_show', 'expired'])->reduce(fn ($c, $r) => Money::add($c, $fx->toBase($r->total, $r->currency)[0]), '0')])->values()->all();
        return [['source' => ['Channel', 'text'], 'bookings' => ['Bookings', 'int'], 'nights' => ['Nights', 'int'], 'cancelled' => ['Cancelled', 'int'], 'value' => ['Value', 'money']], $rows];
    }

    private function cancellations(array $f): array
    {
        return [['reference' => ['Reference', 'text'], 'guest' => ['Guest', 'text'], 'arrival' => ['Arrival', 'date'], 'status' => ['Status', 'text'], 'when' => ['Cancelled on', 'date'], 'reason' => ['Reason', 'text'], 'currency' => ['Currency', 'text'], 'total' => ['Value', 'money']],
            $this->res($f)->whereIn('status', ['cancelled', 'no_show'])->whereBetween('cancelled_at', [$f['from'], $f['to'].' 23:59:59'])->get()->map(fn ($r) => ['reference' => $r->reference, 'guest' => $r->guest->name, 'arrival' => $r->arrival->toDateString(), 'status' => $r->status, 'when' => $r->cancelled_at?->toDateString(), 'reason' => $r->cancel_reason, 'currency' => $r->currency, 'total' => $r->total])->all()];
    }

    private function guests(array $f): array
    {
        return [['name' => ['Guest', 'text'], 'nationality' => ['Nationality', 'text'], 'class' => ['Class', 'text'], 'stays' => ['Stays in period', 'int'], 'nights' => ['Nights', 'int'], 'last' => ['Last arrival', 'date']],
            $this->res($f)->whereIn('status', ['checked_in', 'checked_out'])->whereBetween('arrival', [$f['from'], $f['to']])->get()->groupBy('guest_id')->map(fn ($g) => ['name' => $g[0]->guest->name, 'nationality' => $g[0]->guest->nationality, 'class' => $g[0]->guest->classification, 'stays' => $g->count(), 'nights' => $g->sum('nights'), 'last' => $g->max('arrival')->toDateString()])->sortByDesc('nights')->values()->all()];
    }

    private function loyalty(array $f): array
    {
        return [['name' => ['Guest', 'text'], 'tier' => ['Tier', 'text'], 'points' => ['Points', 'int'], 'lifetime' => ['Lifetime points', 'int']], Guest::where('lifetime_points', '>', 0)->orderByDesc('lifetime_points')->get()->map(fn ($g) => ['name' => $g->name, 'tier' => LoyaltyService::tier($g)?->name, 'points' => $g->loyalty_points, 'lifetime' => $g->lifetime_points])->all()];
    }

    private function feedback(array $f): array
    {
        return [['date' => ['Date', 'date'], 'property' => ['Property', 'text'], 'guest' => ['Guest', 'text'], 'kind' => ['Kind', 'text'], 'rating' => ['Rating', 'int'], 'comments' => ['Comments', 'text'], 'status' => ['Status', 'text']],
            Feedback::with('guest', 'property')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->whereBetween('created_at', [$f['from'], $f['to'].' 23:59:59'])->latest()->get()->map(fn ($r) => ['date' => $r->created_at->toDateString(), 'property' => $r->property->name, 'guest' => $r->guest?->name, 'kind' => $r->kind, 'rating' => $r->rating, 'comments' => $r->comments, 'status' => $r->status])->all()];
    }

    private function revenue(array $f): array
    {
        $tb = array_filter(app(LedgerService::class)->trialBalance($f['from'], $f['to'], $f['property_id'] ? (int) $f['property_id'] : null), fn ($r) => $r['account']->type === 'income');
        return [['code' => ['Account', 'text'], 'name' => ['Name', 'text'], 'amount' => ['Revenue', 'money']], array_values(array_map(fn ($r) => ['code' => $r['account']->code, 'name' => $r['account']->name, 'amount' => Money::neg($r['balance'])], $tb))];
    }

    private function payments(array $f): array
    {
        return [['number' => ['Receipt', 'text'], 'date' => ['Date', 'date'], 'folio' => ['Folio', 'text'], 'kind' => ['Kind', 'text'], 'method' => ['Method', 'text'], 'currency' => ['Currency', 'text'], 'amount' => ['Amount', 'money'], 'rate' => ['Rate', 'text'], 'base' => ['In accounting currency', 'money']],
            Payment::with('folio')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->when($f['currency'], fn ($q, $v) => $q->where('currency', $v))->whereBetween('received_at', [$f['from'], $f['to'].' 23:59:59'])->orderBy('id')->get()
                ->map(fn ($p) => ['number' => $p->number, 'date' => $p->received_at->toDateString(), 'folio' => $p->folio?->number, 'kind' => $p->kind, 'method' => $p->provider ?: $p->method, 'currency' => $p->currency, 'amount' => $p->kind === 'refund' ? Money::neg($p->amount) : $p->amount, 'rate' => (string) (float) $p->rate_to_base, 'base' => $p->kind === 'refund' ? Money::neg($p->base_amount) : $p->base_amount])->all()];
    }

    private function outstanding(array $f): array
    {
        return [['folio' => ['Folio', 'text'], 'guest' => ['Guest', 'text'], 'company' => ['Company', 'text'], 'status' => ['Status', 'text'], 'currency' => ['Currency', 'text'], 'balance' => ['Balance', 'money']],
            Folio::with('guest', 'company')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->whereIn('status', ['open', 'city_ledger'])->get()->map(fn ($x) => ['folio' => $x->number, 'guest' => $x->guest->name, 'company' => $x->company?->name, 'status' => $x->status, 'currency' => $x->currency, 'balance' => $x->balance()])->filter(fn ($r) => ! Money::isZero($r['balance']))->values()->all()];
    }

    private function taxes(array $f): array
    {
        return [['code' => ['Tax', 'text'], 'amount' => ['Collected', 'money']], JournalLine::whereHas('account', fn ($q) => $q->where('key', 'tax_payable'))->join('journal_entries as e', 'e.id', '=', 'journal_lines.journal_entry_id')->whereBetween('e.entry_date', [$f['from'], $f['to']])->when($f['property_id'], fn ($q, $v) => $q->where('e.property_id', $v))->groupBy('journal_lines.memo')->selectRaw("coalesce(journal_lines.memo,'Other') code, sum(credit)-sum(debit) amount")->get()->map->only('code', 'amount')->all()];
    }

    private function invoices(array $f): array
    {
        $docs = FiscalDocument::get()->keyBy('invoice_id');
        return [['number' => ['Number', 'text'], 'type' => ['Type', 'text'], 'date' => ['Date', 'date'], 'customer' => ['Customer', 'text'], 'currency' => ['Currency', 'text'], 'net' => ['Net', 'money'], 'tax' => ['Tax', 'money'], 'total' => ['Total', 'money'], 'fiscal' => ['Fiscal status', 'text'], 'receipt' => ['Fiscal receipt', 'text']],
            Invoice::when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->when($f['currency'], fn ($q, $v) => $q->where('currency', $v))->whereBetween('issued_at', [$f['from'], $f['to'].' 23:59:59'])->orderBy('id')->get()->map(fn ($i) => ['number' => $i->number, 'type' => $i->type, 'date' => $i->issued_at->toDateString(), 'customer' => $i->customer_name, 'currency' => $i->currency, 'net' => $i->net, 'tax' => $i->tax, 'total' => $i->total, 'fiscal' => $i->fiscal_status, 'receipt' => $docs[$i->id]->receipt_number ?? null])->all()];
    }

    private function trial_balance(array $f): array
    {
        return [['code' => ['Code', 'text'], 'name' => ['Account', 'text'], 'debit' => ['Debit', 'money'], 'credit' => ['Credit', 'money']], array_map(fn ($r) => ['code' => $r['account']->code, 'name' => $r['account']->name, 'debit' => Money::cmp($r['balance'], 0) > 0 ? $r['balance'] : '0', 'credit' => Money::cmp($r['balance'], 0) < 0 ? Money::neg($r['balance']) : '0'], app(LedgerService::class)->trialBalance(null, $f['to'], $f['property_id'] ? (int) $f['property_id'] : null))];
    }

    private function budget(array $f): array
    {
        $a = CarbonImmutable::parse($f['from']); $b = CarbonImmutable::parse($f['to']);
        $actual = collect(app(LedgerService::class)->trialBalance($a->startOfMonth()->toDateString(), $b->endOfMonth()->toDateString(), $f['property_id'] ? (int) $f['property_id'] : null))->keyBy(fn ($r) => $r['account']->id);
        $rows = \App\Models\Budget::with('account')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->whereRaw('year*12+month between ? and ?', [$a->year * 12 + $a->month, $b->year * 12 + $b->month])->get()->groupBy('account_id')->map(function ($g, $id) use ($actual) {
            $bud = Money::sum($g, 'amount'); $act = $actual[$id]['balance'] ?? '0';
            if ($g[0]->account->type === 'income') $act = Money::neg($act);
            return ['name' => $g[0]->account->code.' '.$g[0]->account->name, 'budget' => $bud, 'actual' => $act, 'difference' => Money::sub($act, $bud)];
        })->values()->all();
        return [['name' => ['Account', 'text'], 'budget' => ['Budget', 'money'], 'actual' => ['Actual', 'money'], 'difference' => ['Difference', 'money']], $rows];
    }

    private function rooms(array $f): array
    {
        $fx = app(FxService::class);
        $rr = ReservationRoom::with('room.roomType', 'reservation')->whereNotNull('room_id')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->when($f['room_type_id'], fn ($q, $v) => $q->where('room_type_id', $v))->whereIn('status', ['in_house', 'departed'])->where('arrival', '<=', $f['to'])->where('departure', '>', $f['from'])->get();
        $rows = $rr->groupBy('room_id')->map(function ($g) use ($f, $fx) {
            $n = 0; $v = '0';
            foreach ($g as $x) foreach ($x->nightly as $d => $rate) if ($d >= $f['from'] && $d <= $f['to']) { $n++; $v = Money::add($v, $fx->toBase($rate, $x->reservation->currency, $d)[0]); }
            return ['room' => $g[0]->room->number, 'type' => $g[0]->room->roomType->name, 'nights' => $n, 'value' => $v];
        })->sortByDesc('nights')->values()->all();
        return [['room' => ['Room', 'text'], 'type' => ['Type', 'text'], 'nights' => ['Nights sold', 'int'], 'value' => ['Room charges, tax included as priced', 'money']], $rows];
    }

    private function housekeeping(array $f): array
    {
        $rows = HousekeepingTask::with('assignee')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->whereBetween('created_at', [$f['from'], $f['to'].' 23:59:59'])->get()->groupBy('assigned_to')->map(function ($g) {
            $done = $g->whereNotNull('finished_at')->whereNotNull('started_at');
            return ['who' => $g[0]->assignee?->name ?? 'Unassigned', 'tasks' => $g->count(), 'done' => $done->count(), 'minutes' => (int) round($done->avg(fn ($t) => $t->started_at->diffInMinutes($t->finished_at)) ?? 0)];
        })->values()->all();
        return [['who' => ['Attendant', 'text'], 'tasks' => ['Tasks', 'int'], 'done' => ['Finished', 'int'], 'minutes' => ['Average minutes', 'int']], $rows];
    }

    private function maintenance(array $f): array
    {
        return [['number' => ['Number', 'text'], 'title' => ['Work', 'text'], 'room' => ['Room', 'text'], 'severity' => ['Severity', 'text'], 'status' => ['Status', 'text'], 'opened' => ['Opened', 'date'], 'resolved' => ['Resolved', 'date'], 'cost' => ['Cost', 'money']],
            MaintenanceRequest::with('room')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->whereBetween('created_at', [$f['from'], $f['to'].' 23:59:59'])->get()->map(fn ($m) => ['number' => $m->number, 'title' => $m->title, 'room' => $m->room?->number, 'severity' => $m->severity, 'status' => $m->status, 'opened' => $m->created_at->toDateString(), 'resolved' => $m->resolved_at?->toDateString(), 'cost' => $m->cost])->all()];
    }

    private function stock(array $f): array
    {
        return [['sku' => ['SKU', 'text'], 'name' => ['Item', 'text'], 'category' => ['Category', 'text'], 'on_hand' => ['On hand', 'text'], 'cost' => ['Average cost', 'money'], 'value' => ['Value', 'money']], InventoryItem::withSum('levels as on_hand', 'quantity')->orderBy('name')->get()->map(fn ($i) => ['sku' => $i->sku, 'name' => $i->name, 'category' => $i->category, 'on_hand' => (float) $i->on_hand.' '.$i->unit, 'cost' => $i->average_cost, 'value' => Money::mul($i->on_hand ?? 0, $i->average_cost)])->all()];
    }

    private function purchases(array $f): array
    {
        return [['number' => ['Order', 'text'], 'supplier' => ['Supplier', 'text'], 'date' => ['Date', 'date'], 'status' => ['Status', 'text'], 'currency' => ['Currency', 'text'], 'total' => ['Total', 'money']], PurchaseOrder::with('supplier')->whereBetween('created_at', [$f['from'], $f['to'].' 23:59:59'])->get()->map(fn ($p) => ['number' => $p->number, 'supplier' => $p->supplier->name, 'date' => $p->created_at->toDateString(), 'status' => $p->status, 'currency' => $p->currency, 'total' => $p->total])->all()];
    }

    private function menu(array $f): array
    {
        return [['name' => ['Item', 'text'], 'quantity' => ['Sold', 'int'], 'sales' => ['Sales, as priced', 'money']], \App\Models\PosOrderItem::whereHas('posOrder', fn ($q) => $q->where('status', '!=', 'cancelled')->when($f['property_id'], fn ($q, $v) => $q->where('property_id', $v))->whereBetween('created_at', [$f['from'], $f['to'].' 23:59:59']))->groupBy('name')->selectRaw('name, sum(quantity) quantity, sum(quantity*unit_price) sales')->orderByDesc('quantity')->get()->map->only('name', 'quantity', 'sales')->all()];
    }

    private function payroll(array $f): array
    {
        $rows = [];
        $codes = [];
        foreach (PayrollRun::with('payslips.employee')->whereBetween('period', [substr($f['from'], 0, 7), substr($f['to'], 0, 7)])->orderBy('period')->get() as $run) foreach ($run->payslips as $p) {
            $r = ['period' => $run->period, 'code' => $p->employee->code, 'name' => "{$p->employee->first_name} {$p->employee->last_name}", 'ss' => $p->employee->social_security_number, 'gross' => $p->gross, 'tax' => $p->breakdown['income_tax']];
            foreach ($p->breakdown['employee'] as $c) { $codes["ee_{$c['code']}"] = "{$c['name']} (employee)"; $r["ee_{$c['code']}"] = $c['amount']; }
            foreach ($p->breakdown['employer'] as $c) { $codes["er_{$c['code']}"] = "{$c['name']} (employer)"; $r["er_{$c['code']}"] = $c['amount']; }
            $rows[] = $r + ['net' => $p->net];
        }
        return [['period' => ['Period', 'text'], 'code' => ['Code', 'text'], 'name' => ['Employee', 'text'], 'ss' => ['Social security no.', 'text'], 'gross' => ['Gross', 'money'], 'tax' => ['Income tax', 'money']] + array_map(fn ($l) => [$l, 'money'], $codes) + ['net' => ['Net pay', 'money']], $rows];
    }

    public function dashboard(?int $property, int $days = 30): array
    {
        $t = Tenancy::current()->tenant();
        $today = CarbonImmutable::now($t->timezone)->toDateString();
        $p = fn ($q) => $q->when($property, fn ($q) => $q->where('property_id', $property));
        $rooms = $p(Room::where('is_active', true))->get(['id', 'status']);
        $occupied = $rooms->whereIn('status', ['occupied', 'checkout'])->count();
        $from = CarbonImmutable::parse($today)->subDays($days - 1)->toDateString();
        $daily = $this->daily($from, $today, $property);
        $rev = Money::sum($daily, 'revenue');
        $sold = array_sum(array_column($daily, 'sold'));
        $avail = array_sum(array_column($daily, 'rooms'));
        $forecast = $this->daily(CarbonImmutable::parse($today)->addDay()->toDateString(), CarbonImmutable::parse($today)->addDays(14)->toDateString(), $property);
        $recent = $p(Reservation::where('created_at', '>=', $from))->get(['status', 'source', 'guest_id']);
        $pay = $p(Payment::where('received_at', '>=', $from)->where('kind', '!=', 'refund'))->get()->groupBy(fn ($x) => $x->provider ?: $x->method)->map(fn ($g) => (float) Money::sum($g, 'base_amount'));
        $fx = app(FxService::class);
        $due = '0';
        foreach ($p(Folio::where(fn ($q) => $q->where('status', 'city_ledger')->orWhere(fn ($q) => $q->where('status', 'open')->whereHas('lines'))))->get() as $f) { try { if (Money::cmp($b = $f->balance(), 0) > 0) $due = Money::add($due, $fx->toBase($b, $f->currency)[0]); } catch (DomainException) {} }
        $dept = array_map(fn ($r) => ['name' => $r['name'], 'amount' => (float) $r['amount']], $this->run('revenue', ['from' => $from, 'to' => $today, 'property_id' => $property])['rows']);
        $stayed = $p(Stay::query())->get(['guest_id'])->countBy('guest_id');
        return [
            'today' => $today, 'rooms' => $rooms->count(), 'occupied' => $occupied, 'ready' => $rooms->where('status', 'ready')->count(), 'out' => $rooms->where('status', 'maintenance')->count(), 'turning' => $rooms->whereIn('status', ['dirty', 'cleaning', 'inspection'])->count(),
            'reserved' => $p(ReservationRoom::where('status', 'booked')->where('arrival', $today))->count(), 'occupancy' => $rooms->count() ? round($occupied / $rooms->count() * 100, 1) : 0,
            'arrivals' => $p(Reservation::whereIn('status', ['confirmed'])->where('arrival', $today))->count(), 'departures' => $p(ReservationRoom::where('status', 'in_house')->where('departure', '<=', $today))->count(),
            'room_revenue' => $rev, 'adr' => $sold ? Money::round(Money::div($rev, $sold), $t->currency) : '0', 'revpar' => $avail ? Money::round(Money::div($rev, $avail), $t->currency) : '0', 'occ30' => $avail ? round($sold / $avail * 100, 1) : 0,
            'outstanding' => $due, 'daily' => $daily, 'forecast' => $forecast, 'payments' => $pay, 'departments' => $dept, 'sources' => $recent->countBy('source'), 'cancel_rate' => $recent->count() ? round($recent->whereIn('status', ['cancelled', 'no_show'])->count() / $recent->count() * 100, 1) : 0,
            'returning' => $stayed->count() ? round($stayed->filter(fn ($n) => $n > 1)->count() / $stayed->count() * 100, 1) : 0, 'properties' => \App\Models\Property::count(),
        ];
    }
}
