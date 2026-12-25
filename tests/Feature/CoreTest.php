<?php

namespace Tests\Feature;

use App\Models\ExchangeRate;
use App\Models\Folio;
use App\Models\HousekeepingTask;
use App\Models\Invoice;
use App\Models\JournalLine;
use App\Models\Payment;
use App\Models\RatePlan;
use App\Models\RateRule;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Services\AvailabilityService;
use App\Services\DomainException;
use App\Services\FolioService;
use App\Services\HousekeepingService;
use App\Services\InvoiceService;
use App\Services\LedgerService;
use App\Services\PaymentService;
use App\Services\RateService;
use App\Services\ReservationService;
use App\Services\StayService;
use App\Support\Money;
use App\Support\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreTest extends TestCase
{
    public function test_queries_without_a_tenant_refuse_to_run(): void
    {
        Tenancy::current()->set(null);
        $this->expectException(\RuntimeException::class);
        Reservation::count();
    }

    public function test_tenants_cannot_see_or_reference_each_other(): void
    {
        $a = $this->hotel('Alpha');
        $ra = $this->book();
        $room = Room::first();
        $this->hotel('Beta');
        $this->assertNull(Reservation::find($ra->id));
        $this->assertSame(0, Reservation::count());
        // The database itself rejects a row in Beta that points at Alpha's room.
        $this->expectException(QueryException::class);
        DB::table('room_nights')->insert(['tenant_id' => $this->tenant->id, 'room_id' => $room->id, 'night' => '2030-01-01', 'source' => 'stay', 'source_id' => 1]);
    }

    public function test_overbooking_is_refused_for_unassigned_and_assigned_rooms(): void
    {
        $this->hotel(rooms: 2);
        $this->book(3);
        $this->book(1, ['room_id' => Room::first()->id]);
        $this->assertSame(0, app(AvailabilityService::class)->free($this->type, $this->property->today()->toDateString(), $this->property->today()->addDay()->toDateString()));
        $this->expectException(DomainException::class);
        $this->book(1);
    }

    public function test_back_to_back_bookings_are_allowed(): void
    {
        $this->hotel(rooms: 1);
        $this->book(2);
        $t = $this->property->today();
        $r = $this->book(1, ['arrival' => $t->addDays(2)->toDateString(), 'departure' => $t->addDays(3)->toDateString()]);
        $this->assertSame('confirmed', $r->status);
    }

    public function test_the_same_submission_twice_makes_one_booking(): void
    {
        $this->hotel();
        $a = $this->book(1, ['idempotency_key' => 'k1']);
        $b = $this->book(1, ['idempotency_key' => 'k1']);
        $this->assertSame($a->id, $b->id);
    }

    public function test_full_stay_from_booking_to_ready_room(): void
    {
        $this->hotel();
        $this->property->update(['late_checkout_fee' => 12100]);
        $room = Room::first();
        $r = $this->book(2, ['room_id' => $room->id]);
        $this->assertSame(0, Money::cmp($r->total, 121000));
        $this->assertSame(0, Money::cmp($r->net, 100000)); // 60,500 includes 18% VAT + 3% tourism tax
        app(PaymentService::class)->receive($r->folio, 'cash', 'RWF', 50000);
        $this->assertSame('50000', app(FolioService::class)::class ? Money::round(Money::neg(app(LedgerService::class)->folioBalance($r->folio->id, 'deposits')), 'RWF') : '');

        $stay = app(StayService::class)->checkIn($r->rooms->first());
        $this->assertSame('occupied', $room->refresh()->status);
        $this->assertTrue(Money::isZero(app(LedgerService::class)->folioBalance($r->folio->id, 'deposits')));

        $this->travel(2)->days();
        $this->travelTo($this->property->at($this->property->today(), '09:00'));
        try { app(StayService::class)->checkOut($stay); $this->fail('Must not check out with a balance'); } catch (DomainException $e) { $this->assertStringContainsString('Outstanding', $e->getMessage()); }
        $folio = Folio::find($r->folio->id);
        $this->assertSame(0, Money::cmp($folio->balance(), 71000));
        app(PaymentService::class)->receive($folio, 'mobile', 'RWF', 71000);
        app(StayService::class)->checkOut($stay->refresh());

        $this->assertSame('closed', $stay->refresh()->status);
        $this->assertSame('dirty', $room->refresh()->status);
        $this->assertSame('closed', $folio->refresh()->status);
        $inv = Invoice::where('type', 'invoice')->first();
        $this->assertSame(0, Money::cmp($inv->total, 121000));
        $this->assertSame('not_configured', $inv->fiscal_status);

        // Not sellable for check-in until cleaned and inspected.
        $r2 = $this->book(1, ['room_id' => $room->id]);
        try { app(StayService::class)->checkIn($r2->rooms->first()); $this->fail('Dirty room must be refused'); } catch (DomainException) {}
        $hk = app(HousekeepingService::class);
        $t = HousekeepingTask::first();
        $hk->start($t);
        try { $hk->finish($t, [0]); $this->fail('Checklist must be complete'); } catch (DomainException) {}
        $hk->finish($t, [0, 1, 2, 3, 4, 5]);
        $this->assertSame('inspection', $room->refresh()->status);
        $hk->inspect($t->refresh(), true);
        $this->assertSame('ready', $room->refresh()->status);
        app(StayService::class)->checkIn($r2->rooms->first()->refresh());
        $this->assertBooksBalance();
    }

    public function test_foreign_currency_keeps_original_amounts_and_books_exchange_difference(): void
    {
        $this->hotel();
        $today = $this->property->today()->toDateString();
        ExchangeRate::create(['from_currency' => 'USD', 'to_currency' => 'RWF', 'rate' => 1450, 'effective_on' => $today]);
        ExchangeRate::create(['from_currency' => 'EUR', 'to_currency' => 'RWF', 'rate' => 1600, 'effective_on' => $today]);
        $this->property->update(['currency' => 'USD']);
        $this->type->update(['base_rate' => 121]);
        $r = $this->book(1, ['currency' => 'USD', 'room_id' => Room::first()->id]);
        $s = app(StayService::class)->checkIn($r->rooms->first());
        $this->travel(1)->days();
        $this->travelTo($this->property->at($this->property->today(), '08:00'));
        app(StayService::class)->prepareCheckout($s);
        // Next day the franc has moved.
        ExchangeRate::create(['from_currency' => 'USD', 'to_currency' => 'RWF', 'rate' => 1500, 'effective_on' => $this->property->today()->toDateString()]);
        $svc = app(PaymentService::class);
        $f = $r->folio;
        $p = $svc->receive($f, 'cash', 'RWF', 75000); // USD 50
        $this->assertSame(0, Money::cmp($p->folio_amount, 50));
        $this->assertSame('RWF', $p->currency);
        $e = $svc->receive($f, 'cash', 'EUR', 10); // 16,000 RWF = USD 10.67
        $this->assertSame(0, Money::cmp($e->folio_amount, '10.67'));
        $this->assertSame(0, Money::cmp($e->base_amount, 16000));
        $svc->receive($f, 'cash', 'USD', $f->balance());
        $this->assertTrue(Money::isZero($f->balance()));
        app(StayService::class)->checkOut($s->refresh());
        $gain = JournalLine::whereHas('account', fn ($q) => $q->where('key', 'fx_gain'))->sum('credit');
        $this->assertSame(1, Money::cmp($gain, 6000)); // 121 USD x 50 francs, give or take a cent of rounding on the euros
        $this->assertTrue(Money::isZero(app(LedgerService::class)->folioBalance($f->id, 'guest_ledger')));
        $this->assertBooksBalance();
    }

    public function test_refund_needs_approval_uses_original_rate_and_cannot_exceed_payment(): void
    {
        $this->hotel();
        ExchangeRate::create(['from_currency' => 'USD', 'to_currency' => 'RWF', 'rate' => 1450, 'effective_on' => now()->toDateString()]);
        $r = $this->book();
        $svc = app(PaymentService::class);
        $p = $svc->receive($r->folio, 'cash', 'USD', 40);
        $this->travel(3)->days();
        ExchangeRate::create(['from_currency' => 'USD', 'to_currency' => 'RWF', 'rate' => 1600, 'effective_on' => now()->toDateString()]);
        $rq = $svc->requestRefund($p, 20, 'Changed plans');
        $this->assertSame(1, Payment::count());
        try { $svc->requestRefund($p, 21, 'Too much'); $this->fail(); } catch (DomainException) {}
        $this->tenant->update(['settings' => ['allow_self_approval' => false] + $this->tenant->settings]);
        try { $svc->decideRefund($rq, true); $this->fail('Requester must not approve'); } catch (DomainException) {}
        $this->actAs($this->staff('Finance Manager'));
        $svc->decideRefund($rq, true);
        $out = Payment::where('kind', 'refund')->first();
        $this->assertSame(0, Money::cmp($out->base_amount, 29000));
        $this->assertBooksBalance();
    }

    public function test_credit_note_reverses_invoice_and_accounting(): void
    {
        $this->hotel();
        $r = $this->book(1, ['room_id' => Room::first()->id]);
        $s = app(StayService::class)->checkIn($r->rooms->first());
        app(FolioService::class)->charge($r->folio, 'laundry', 'Laundry', 11800);
        app(PaymentService::class)->receive($r->folio, 'cash', 'RWF', 72300);
        app(StayService::class)->checkOut($s);
        $inv = Invoice::where('type', 'invoice')->first();
        $this->assertSame(0, Money::cmp($inv->total, 72300));
        $cn = app(InvoiceService::class)->credit($inv, 'Wrong guest');
        $this->assertSame(0, Money::cmp($cn->total, -72300));
        $this->assertSame(0, Money::cmp($r->folio->refresh()->balance(), -72300));
        $this->assertSame('open', $r->folio->status);
        try { app(InvoiceService::class)->credit($inv, 'Again'); $this->fail(); } catch (DomainException) {}
        $rev = JournalLine::whereHas('account', fn ($q) => $q->where('type', 'income'))->selectRaw('sum(debit)-sum(credit) v')->value('v');
        $this->assertTrue(Money::isZero($rev));
        $this->assertBooksBalance();
    }

    public function test_posted_journals_cannot_be_changed_even_by_sql(): void
    {
        $this->hotel();
        app(PaymentService::class)->receive($this->book()->folio, 'cash', 'RWF', 1000);
        $this->expectException(QueryException::class);
        DB::table('journal_lines')->update(['debit' => 1]);
    }

    public function test_extension_transfer_and_early_departure(): void
    {
        $this->hotel(rooms: 2);
        [$a, $b] = Room::orderBy('number')->get()->all();
        $r = $this->book(1, ['room_id' => $a->id]);
        $t = $this->property->today();
        $s = app(StayService::class)->checkIn($r->rooms->first());
        $before = $s->expires_at;
        app(ReservationService::class)->changeDates($r, $t->toDateString(), $t->addDays(4)->toDateString());
        $this->assertTrue($s->refresh()->expires_at->gt($before));
        $this->assertSame(4, RoomNight::where('room_id', $a->id)->count());
        $this->travel(1)->days();
        app(StayService::class)->transfer($s->refresh(), $b);
        $this->assertSame([1, 3], [RoomNight::where('room_id', $a->id)->count(), RoomNight::where('room_id', $b->id)->count()]);
        $this->assertSame('dirty', $a->refresh()->status);
        $this->travel(1)->days();
        $this->travelTo($this->property->at($this->property->today(), '08:00'));
        app(StayService::class)->prepareCheckout($s->refresh());
        $this->assertSame(0, Money::cmp($r->folio->balance(), 121000)); // two nights used, two released
        $this->assertSame(1, RoomNight::where('room_id', $b->id)->count());
        $this->assertSame($this->property->today()->toDateString(), $r->refresh()->departure->toDateString());
    }

    public function test_seasonal_rules_need_approval_and_explain_the_price(): void
    {
        $this->hotel();
        $t = $this->property->today();
        $rule = RateRule::create(['property_id' => $this->property->id, 'name' => 'Festive', 'starts_on' => $t->toDateString(), 'ends_on' => $t->addDays(10)->toDateString(), 'adjust_type' => 'percent', 'adjust_value' => 20]);
        $plan = RatePlan::create(['property_id' => $this->property->id, 'name' => 'B&B', 'code' => 'BB', 'adjust_type' => 'fixed', 'adjust_value' => 5000]);
        $q = fn () => app(RateService::class)->quote($this->type, $plan, $t->toDateString(), $t->addDay()->toDateString());
        $this->assertSame(0, Money::cmp($q()['gross'], 65500));
        $rule->update(['status' => 'approved']);
        $x = $q();
        $this->assertSame(0, Money::cmp($x['gross'], 77600));
        $this->assertCount(3, reset($x['nights'])['why']);
    }

    public function test_serious_maintenance_takes_room_off_sale_until_approved(): void
    {
        $this->hotel(rooms: 1);
        $room = Room::first();
        $hk = app(HousekeepingService::class);
        [$m] = $hk->report(['property_id' => $this->property->id, 'room_id' => $room->id, 'title' => 'Burst pipe', 'severity' => 'critical', 'expected_days' => 3]);
        $this->assertSame('maintenance', $room->refresh()->status);
        try { $this->book(1); $this->fail('Blocked room sold'); } catch (DomainException) {}
        $hk->resolve($m, 'Pipe replaced', 30000);
        try { $this->book(1); $this->fail('Sold before approval'); } catch (DomainException) {}
        $hk->approve($m);
        $this->assertSame('dirty', $room->refresh()->status);
        $this->assertSame('confirmed', $this->book(1)->status);
    }

    public function test_cancellation_policy_and_hold_expiry(): void
    {
        $this->hotel(rooms: 1);
        $plan = RatePlan::create(['property_id' => $this->property->id, 'name' => 'Saver', 'code' => 'NR', 'is_refundable' => false]);
        $r = $this->book(1, ['rate_plan_id' => $plan->id]);
        app(PaymentService::class)->receive($r->folio, 'cash', 'RWF', 60500);
        app(ReservationService::class)->cancel($r, 'Changed mind');
        $this->assertTrue(Money::isZero($r->folio->balance()));
        $h = $this->book(1, ['status' => 'hold']);
        try { $this->book(1); $this->fail('Held room sold'); } catch (DomainException) {}
        $this->travel(31)->minutes();
        $this->artisan('erp:minute');
        $this->assertSame('expired', $h->refresh()->status);
        $this->assertSame('confirmed', $this->book(1)->status);
        $this->assertBooksBalance();
    }
}
