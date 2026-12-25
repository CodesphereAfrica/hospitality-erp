<?php

namespace Tests\Feature;

use App\Jobs\BuildExport;
use App\Models\Employee;
use App\Models\ExportJob;
use App\Models\FiscalDocument;
use App\Models\Folio;
use App\Models\Integration;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\MenuIngredient;
use App\Models\MenuItem;
use App\Models\MessageLog;
use App\Models\Outlet;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PayrollRun;
use App\Models\PosOrder;
use App\Models\Property;
use App\Models\PurchaseOrder;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\Room;
use App\Models\ServiceRequest;
use App\Models\StatutoryRule;
use App\Models\Stay;
use App\Models\StockLevel;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AvailabilityService;
use App\Services\DomainException;
use App\Services\FolioService;
use App\Services\InventoryService;
use App\Services\PayrollService;
use App\Services\ReservationService;
use App\Services\StayService;
use App\Services\SubscriptionService;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AcceptanceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    /** Requests replace the tenant context; put ours back before reading models directly. */
    private function back(): void { $this->actAs($this->owner); }

    private function inHouse(): Stay
    {
        return app(StayService::class)->checkIn($this->book(2, ['room_id' => Room::where('status', 'ready')->first()->id])->rooms->first());
    }

    // 1, 2, 19
    public function test_an_organization_registers_subscribes_pays_and_lapses_without_losing_data(): void
    {
        $this->post('/register', ['name' => 'Jeanne', 'email' => 'jeanne@example.com', 'password' => 'Password123', 'password_confirmation' => 'Password123', 'organization' => 'Akagera Lodge', 'property_type' => 'lodge', 'country' => 'RW', 'currency' => 'RWF', 'timezone' => 'Africa/Kigali', 'plan' => 'starter', 'interval' => 'monthly', 'terms' => '1'])->assertRedirect('/app');
        $this->tenant = Tenant::where('name', 'Akagera Lodge')->firstOrFail();
        $this->owner = User::where('email', 'jeanne@example.com')->first();
        $sub = $this->tenant->subscription;
        $this->assertSame('trial', $sub->status);
        $this->actAs($this->owner);
        $this->get('/app')->assertOk();

        $this->post('/app/subscription', ['plan_id' => $sub->plan_id, 'interval' => 'monthly'])->assertSessionHas('ok');
        $inv = $sub->invoices()->first();
        $this->assertSame(0, Money::cmp($inv->amount, 29));
        $url = $this->post("/app/subscription/{$inv->id}/pay", ['provider' => 'sandbox'])->headers->get('Location');
        // Coming back to the success page without paying activates nothing.
        $ref = basename($url);
        $this->get("/app/subscription/return/$ref");
        $this->assertSame('trial', $sub->refresh()->status);
        $this->post($url, ['result' => 'pay']);
        $this->get("/app/subscription/return/$ref")->assertSessionHas('ok');
        $this->assertSame('active', $sub->refresh()->status);
        $this->assertSame('paid', $inv->refresh()->status);
        // Subscription money never appears in the hotel's own books.
        $this->back();
        $this->assertSame(0, Payment::count());

        $svc = app(SubscriptionService::class);
        $this->travelTo($sub->period_end->copy()->addHour());
        $svc->tick();
        $this->assertSame('past_due', $sub->refresh()->status);
        $this->assertTrue($sub->allowsWrites());
        $this->travel(8)->days();
        $svc->tick();
        $this->assertSame('suspended', $sub->refresh()->status);
        $this->actAs($this->owner);
        $this->get('/app/reservations')->assertOk();
        $this->post('/app/list/buildings', ['name' => 'X', 'floors' => 1, 'property_id' => Property::first()->id])->assertSessionHas('error');
        $this->back();
        $this->assertSame(1, Property::count());
        $this->post('/app/data-export')->assertOk();
        $open = $sub->invoices()->where('status', 'open')->first();
        $svc->markPaid($open);
        $this->assertSame('active', $sub->refresh()->status);
        $this->assertTrue($sub->period_end->gt(now()->addDays(27)));
    }

    // 3, 4
    public function test_company_identity_properties_and_rooms(): void
    {
        $this->hotel();
        $t = $this->tenant;
        $this->post('/app/settings', ['name' => 'Kivu View Ltd', 'trading_name' => 'Kivu View', 'tax_id' => '123456789', 'timezone' => 'Africa/Kigali', 'locale' => 'fr', 'brand_color' => '#224466', 'currency' => 'RWF', 'currencies' => ['USD', 'EUR', 'KES'], 'logo' => UploadedFile::fake()->image('logo.png', 100, 40), 'settings' => ['prices_include_tax' => '1']])->assertSessionHas('ok');
        $t->refresh();
        $this->assertStringStartsWith("tenants/{$t->id}/branding/", $t->logo_path);
        $this->assertContains('KES', $t->currencies());
        $this->get("/app/files/{$t->logo_path}")->assertOk();
        file_put_contents($evil = tempnam(sys_get_temp_dir(), 'up'), '<?php echo 1;');
        $this->post('/app/settings', ['logo' => new UploadedFile($evil, 'x.png', 'image/png', null, true)])->assertSessionHasErrors('logo');
        $this->post('/app/list/properties', ['name' => 'Kivu Annex', 'code' => 'ANX', 'slug' => 'annex', 'type' => 'guesthouse', 'currency' => 'RWF', 'timezone' => 'Africa/Kigali', 'check_in_time' => '14:00', 'check_out_time' => '11:00', 'grace_minutes' => 60, 'late_checkout_fee' => 0, 'early_checkin_fee' => 0, 'hold_minutes' => 30, 'is_active' => 1])->assertSessionHas('ok');
        $this->back();
        $annex = Property::where('code', 'ANX')->firstOrFail();
        // A room cannot use another property's room type.
        $this->post('/app/list/rooms', ['property_id' => $annex->id, 'room_type_id' => $this->type->id, 'number' => '1', 'is_active' => 1])->assertSessionHas('error');
    }

    // 6
    public function test_an_online_booking_changes_what_the_desk_can_sell(): void
    {
        $this->hotel(rooms: 1);
        $this->property->update(['website_enabled' => true]);
        $t = $this->property->today()->addDays(5);
        $u = "/stay/{$this->tenant->slug}/{$this->property->slug}";
        $this->get("$u?arrival={$t->toDateString()}&departure={$t->addDays(2)->toDateString()}&adults=2")->assertOk()->assertSee('121,000');
        $form = ['room_type_id' => $this->type->id, 'arrival' => $t->toDateString(), 'departure' => $t->addDays(2)->toDateString(), 'adults' => 2, 'children' => 0, 'quantity' => 1, 'currency' => 'RWF', 'first_name' => 'Web', 'last_name' => 'Guest', 'email' => 'web@guest.test', 'phone' => '+250788123456', 'terms' => 1, 'idempotency_key' => 'abc'];
        $loc = $this->post($u, $form)->headers->get('Location');
        $this->get($loc)->assertOk()->assertSee('Web Guest');
        $this->post($u, ['idempotency_key' => 'def'] + $form)->assertSessionHas('error');
        $this->back();
        $this->assertSame(1, Reservation::where('source', 'website')->count());
        $this->assertSame(0, app(AvailabilityService::class)->free($this->type, $t->toDateString(), $t->addDay()->toDateString()));
        $this->getJson("/app/reservations/quote?arrival={$t->toDateString()}&departure={$t->addDay()->toDateString()}&currency=RWF")->assertJsonPath('0.free', 0);
    }

    // 7, 8, 9, 10, 11
    public function test_guest_portal_pin_ordering_isolation_and_expiry(): void
    {
        $this->hotel(rooms: 2);
        $store = Warehouse::create(['property_id' => $this->property->id, 'name' => 'Store']);
        $beer = InventoryItem::create(['sku' => 'B', 'name' => 'Beer']);
        app(InventoryService::class)->move($beer, $store, 24, 'opening', ['unit_cost' => 800]);
        $out = Outlet::create(['property_id' => $this->property->id, 'name' => 'Bar', 'warehouse_id' => $store->id]);
        $item = MenuItem::create(['outlet_id' => $out->id, 'name' => 'Beer', 'price' => 2360, 'modifiers' => 'Cold=0']);
        MenuIngredient::create(['menu_item_id' => $item->id, 'inventory_item_id' => $beer->id, 'quantity' => 1]);
        $stay = $this->inHouse();
        [$mine, $other] = [$stay->room, Room::where('id', '!=', $stay->room_id)->first()];
        app(StayService::class)->checkIn($this->book(1, ['room_id' => $other->id])->rooms->first());

        $this->get("/room/{$mine->qr_token}")->assertOk()->assertSee('PIN')->assertDontSee('My bill');
        $this->post("/room/{$mine->qr_token}/enter", ['name' => 'Ann', 'pin' => $stay->pin === '111111' ? '222222' : '111111'])->assertSessionHas('error');
        $this->post("/room/{$mine->qr_token}/request", ['category' => 'towels'])->assertRedirect("/room/{$mine->qr_token}");
        $this->back();
        $this->assertSame(0, ServiceRequest::count());

        $cookie = $this->post("/room/{$mine->qr_token}/enter", ['name' => 'Ann', 'pin' => $stay->pin])->getCookie('guest_stay')->getValue();
        $this->withCookie('guest_stay', $cookie)->withCredentials();
        $this->get("/room/{$mine->qr_token}")->assertSee('My bill');
        $this->get("/room/{$other->qr_token}")->assertDontSee('My bill'); // the same phone at another door
        $this->post("/room/{$mine->qr_token}/request", ['category' => 'towels', 'details' => 'Two'])->assertSessionHas('ok');
        $body = ['outlet_id' => $out->id, 'idempotency_key' => 'k', 'items' => [['menu_item_id' => $item->id, 'quantity' => 2, 'modifiers' => ['Cold', 'Free gold']]]];
        $this->postJson("/room/{$mine->qr_token}/order", $body)->assertOk();
        $this->postJson("/room/{$mine->qr_token}/order", $body)->assertOk(); // double tap
        $this->back();
        $this->assertSame('Housekeeping', ServiceRequest::first()->department);
        $this->assertSame($stay->id, ServiceRequest::first()->stay_id);
        $this->assertSame(1, PosOrder::count());
        $this->assertSame('Cold', PosOrder::first()->items->first()->modifiers);
        $this->assertSame(0, Money::cmp($stay->folio->balance(), 4720));
        $this->assertSame(0, Money::cmp(StockLevel::first()->quantity, 22));

        $this->travel(2)->days();
        $this->travelTo($this->property->at($this->property->today(), '08:00'));
        app(StayService::class)->prepareCheckout($stay->refresh());
        app(\App\Services\PaymentService::class)->receive($stay->folio, 'cash', 'RWF', $stay->folio->balance());
        app(StayService::class)->checkOut($stay->refresh());
        $this->get("/room/{$mine->qr_token}")->assertDontSee('My bill');
        $this->postJson("/room/{$mine->qr_token}/order", ['idempotency_key' => 'z'] + $body)->assertRedirect();
        $this->back();
        $this->assertSame(1, PosOrder::count());
        $this->assertSame('dirty', $mine->refresh()->status);
        $this->assertBooksBalance();
    }

    public function test_pin_guessing_is_stopped(): void
    {
        $this->hotel();
        $s = $this->inHouse();
        $wrong = $s->pin === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) $this->post("/room/{$s->room->qr_token}/enter", ['name' => 'x', 'pin' => $wrong]);
        $this->post("/room/{$s->room->qr_token}/enter", ['name' => 'x', 'pin' => $s->pin])->assertSessionHas('error', 'Too many attempts. Please ask reception.');
    }

    // 13
    public function test_payment_callbacks_are_verified_and_counted_once(): void
    {
        $this->hotel();
        Integration::create(['category' => 'payments', 'provider' => 'flutterwave', 'is_active' => true, 'credentials' => ['secret_key' => 'sk', 'webhook_hash' => 'shh']]);
        $r = $this->book(1);
        Http::fake(['*/v3/payments' => Http::response(['data' => ['link' => 'https://checkout.flutterwave.com/x']])]);
        $this->post("/booking/{$r->public_token}/pay", ['provider' => 'flutterwave'])->assertRedirect('https://checkout.flutterwave.com/x');
        $this->back();
        $i = PaymentIntent::first();
        $status = 'pending'; $amount = 60500;
        Http::fake(['*verify_by_reference*' => function () use (&$status, &$amount, $i) { return Http::response(['data' => ['id' => 77, 'status' => $status, 'amount' => $amount, 'currency' => 'RWF', 'tx_ref' => $i->reference]]); }]);
        $hook = fn ($hash, $id = 77) => $this->postJson("/webhooks/pay/{$this->tenant->slug}/flutterwave", ['data' => ['id' => $id, 'tx_ref' => $i->reference, 'status' => 'successful']], ['verif-hash' => $hash]);
        $hook('wrong')->assertStatus(401);
        // A redirect or a callback that says "success" is not enough while the provider's server disagrees.
        $this->get("/pay/return/{$i->reference}")->assertSessionHas('error');
        $hook('shh', 1)->assertOk();
        $this->back();
        $this->assertSame(0, Payment::count());
        $status = 'successful'; $amount = 500;
        $this->get("/pay/return/{$i->reference}");
        $this->back();
        $this->assertSame('review', $i->refresh()->status);
        $this->assertSame(0, Payment::count());
        $amount = 60500;
        foreach ([2, 3, 3] as $n) $hook('shh', $n)->assertOk();
        $this->get("/pay/return/{$i->reference}")->assertSessionHas('ok');
        $this->back();
        $this->assertSame(1, Payment::count());
        $this->assertTrue(Money::isZero(Money::sub($r->folio->paid(), 60500)));
        $this->assertBooksBalance();
    }

    public function test_mtn_mobile_money_flow(): void
    {
        $this->hotel();
        Integration::create(['category' => 'payments', 'provider' => 'mtn_momo', 'is_active' => true, 'credentials' => ['base_url' => 'https://momo.test', 'environment' => 'sandbox', 'api_user' => 'u', 'api_key' => 'k', 'subscription_key' => 's']]);
        Http::fake(['momo.test/collection/token/' => Http::response(['access_token' => 't']), 'momo.test/collection/v1_0/requesttopay' => Http::response(null, 202), 'momo.test/collection/v1_0/requesttopay/*' => Http::response(['status' => 'SUCCESSFUL', 'amount' => '60500', 'currency' => 'RWF', 'financialTransactionId' => '9'])]);
        $r = $this->book(1);
        $this->post("/app/folios/{$r->folio->id}/request", ['provider' => 'mtn_momo', 'currency' => 'RWF', 'amount' => 60500, 'payer' => '+250 788 123 456'])->assertSessionHas('ok');
        Http::assertSent(fn ($q) => str_ends_with($q->url(), '/requesttopay') && $q['payer']['partyId'] === '250788123456' && $q->hasHeader('X-Reference-Id'));
        $this->travel(1)->minutes();
        $this->artisan('erp:minute');
        $this->back();
        $this->assertSame('mobile', Payment::first()->method);
    }

    // 14, 15
    public function test_rra_submission_retries_safely_and_is_traceable(): void
    {
        $this->hotel();
        Integration::create(['category' => 'fiscal', 'provider' => 'rra_vsdc', 'is_active' => true, 'credentials' => ['base_url' => 'https://vsdc.test', 'tin' => '999000111', 'branch_id' => '00']]);
        $up = false; $sent = [];
        Http::fake(['vsdc.test/*' => function ($q) use (&$up, &$sent) { $sent[] = $q->data(); return $up ? Http::response(['resultCd' => '000', 'resultMsg' => 'ok', 'data' => ['rcptNo' => 12, 'totRcptNo' => 15, 'intrlData' => 'INT', 'rcptSign' => 'SIGN', 'sdcId' => 'SDC1']]) : Http::response('down', 503); }]);
        $r = $this->book(1);
        app(FolioService::class)->charge($r->folio, 'accommodation', 'Room', 60500);
        app(FolioService::class)->charge($r->folio, 'laundry', 'Laundry', 11800);
        $inv = app(\App\Services\InvoiceService::class)->issue($r->folio);
        $this->assertSame('failed', $inv->refresh()->fiscal_status);
        $d = FiscalDocument::first();
        $this->assertNotNull($d->error);
        $this->get("/app/invoices/{$inv->id}/pdf")->assertOk();
        $up = true;
        $this->travel(3)->minutes();
        $this->artisan('erp:minute');
        $this->artisan('erp:minute');
        $this->back();
        $this->assertSame('accepted', $inv->refresh()->fiscal_status);
        $this->assertSame(['accepted', 'SIGN', 'SDC1', 2], [$d->refresh()->status, $d->signature, $d->sdc_id, $d->attempts]);
        $this->assertCount(2, $sent);
        $this->assertSame(json_encode($sent[0]), json_encode($sent[1])); // same invoice number and content both times
        $p = $sent[1];
        $this->assertEquals(10800, $p['totTaxAmt']); // 18% of 50,000 + 10,000
        $this->assertEquals(70800, $p['totAmt']);
        $this->assertStringContainsString('Tourism tax 3% RWF 1500', $p['remark']);
        $this->assertSame([1, 'S', 2], [$p['invcNo'], $p['rcptTyCd'], $p['totItemCnt']]);
    }

    // 16
    public function test_rwanda_payroll_matches_published_example_and_changes_by_date(): void
    {
        $svc = app(PayrollService::class);
        $x = $svc->compute(['basic' => '4953000', 'transport' => '0'], StatutoryRule::for('RW', '2026-06-30')->config, 'RWF');
        // PwC Tax Summaries, Rwanda, sample calculation, employee 1
        $this->assertSame('1449900', $x['income_tax']);
        $this->assertSame(['297180', '14859', '15955'], array_column($x['employee'], 'amount'));
        $this->assertSame('3175106', $x['net']);
        $this->assertSame(['297180', '14859', '99060'], array_column($x['employer'], 'amount'));
        $y = $svc->compute(['basic' => '1000000', 'transport' => '0'], StatutoryRule::for('RW', '2027-01-31')->config, 'RWF');
        $this->assertSame('70000', $y['employee'][0]['amount']);
        $this->assertNull(StatutoryRule::for('KE', '2026-06-30'));

        $this->hotel();
        Employee::create(['code' => 'E1', 'first_name' => 'A', 'last_name' => 'B', 'basic_salary' => 300000, 'hired_on' => '2020-01-01']);
        $run = $svc->draft('2026-11');
        $svc->approve($run);
        $svc->pay($run, \App\Models\BankAccount::where(['kind' => 'bank', 'currency' => 'RWF'])->value('id'));
        $this->assertSame('paid', $run->status);
        $this->assertBooksBalance();
        try { $svc->draft('2026-11'); $this->fail(); } catch (DomainException) {}
        $this->get('/app/payslips/'.$run->payslips()->value('id'))->assertOk();
        $this->hotel('Nairobi Inn', 1, 'KE', 'KES');
        Employee::create(['code' => 'E1', 'first_name' => 'A', 'last_name' => 'B', 'basic_salary' => 300, 'hired_on' => '2020-01-01']);
        $this->expectException(DomainException::class);
        $svc->draft('2026-11');
    }

    // 17
    public function test_roles_are_enforced_on_the_server(): void
    {
        $this->hotel();
        $r = $this->book(1);
        app(\App\Services\PaymentService::class)->receive($r->folio, 'cash', 'RWF', 60500);
        $rq = app(\App\Services\PaymentService::class)->requestRefund(Payment::first(), 1000, 'x');
        $rec = $this->staff('Receptionist');
        $hk = $this->staff('Housekeeping Staff');
        $this->actAs($rec);
        $this->get('/app/desk')->assertOk();
        foreach (['/app/payroll', '/app/journal', '/app/users', '/app/audit', '/app/list/employees', '/app/reports/payroll', '/app/integrations'] as $u) $this->get($u)->assertForbidden();
        $this->post("/app/refunds/{$rq->id}", ['decision' => 'approve'])->assertForbidden();
        $this->post('/app/users/invite', ['email' => 'a@b.co', 'role_id' => 1])->assertForbidden();
        $this->actAs($hk);
        $this->get('/app')->assertRedirect('/app/housekeeping');
        $this->get('/app/reservations')->assertForbidden();
        $this->get("/app/invoices/1/pdf")->assertForbidden();
        // Owner approves only after confirming the password again.
        $this->actAs($this->owner)->withSession(['tenant_id' => $this->tenant->id, 'auth.password_confirmed_at' => 0]);
        $this->post("/app/refunds/{$rq->id}", ['decision' => 'approve'])->assertRedirect('/confirm-password');
        $this->back();
        $this->assertSame('pending', $rq->refresh()->status);
    }

    public function test_nobody_can_grant_more_than_they_have(): void
    {
        $this->hotel();
        $admin = $this->staff('System Administrator');
        $owner = Role::where('name', 'Organization Owner')->first();
        $this->actAs($admin);
        $this->post('/app/users/invite', ['email' => 'x@example.com', 'role_id' => $owner->id, 'access' => 'all'])->assertSessionHas('error');
        $this->post('/app/roles', ['name' => 'Sneaky', 'permissions' => ['payroll.approve']])->assertSessionHas('error');
        $this->back();
        $this->assertNull(Role::where('name', 'Sneaky')->first());
    }

    public function test_property_limits_apply_everywhere(): void
    {
        $this->hotel();
        $b = Property::create(['name' => 'Second', 'code' => 'B2', 'slug' => 'b2', 'currency' => 'RWF', 'timezone' => 'Africa/Kigali']);
        $r = $this->book(1);
        $this->actAs($this->staff('Property Manager', [$b->id]));
        $this->get("/app/reservations/{$r->id}")->assertNotFound();
        $this->assertSame(0, Reservation::count());
        $this->assertSame([$b->id], Property::pluck('id')->all());
        $this->get('/app/reports/reservations')->assertOk()->assertDontSee($r->reference);
    }

    // 18
    public function test_one_tenant_cannot_reach_another_by_url_api_export_file_or_job(): void
    {
        $this->hotel('Alpha');
        $r = $this->book(1);
        $s = $this->inHouse();
        $inv = app(\App\Services\InvoiceService::class)->proforma($r->folio);
        $alpha = $this->tenant;
        Storage::put("tenants/{$alpha->id}/branding/secret.png", 'x');
        $line = $r->rooms->first();
        $exp = ExportJob::create(['user_id' => $this->owner->id, 'report' => 'reservations', 'format' => 'csv', 'params' => []]);
        BuildExport::dispatchSync($alpha->id, $exp->id);
        $this->hotel('Beta');
        foreach (["/app/reservations/{$r->id}", "/app/guests/{$r->guest_id}", "/app/invoices/{$inv->id}/pdf", "/app/list/rooms/{$s->room_id}", "/app/files/tenants/{$alpha->id}/branding/secret.png", "/app/files/tenants/{$this->tenant->id}/../{$alpha->id}/branding/secret.png", "/app/exports/{$exp->id}"] as $u) $this->get($u)->assertNotFound();
        $this->post("/app/stays/{$s->id}/checkout")->assertNotFound();
        $this->post("/app/folios/{$r->folio->id}/pay", ['method' => 'cash', 'currency' => 'RWF', 'amount' => 1, 'idempotency_key' => 'x'])->assertNotFound();
        $this->post("/app/lines/{$line->id}/assign", ['room_id' => $s->room_id])->assertNotFound();
        $this->post('/app/switch', ['tenant_id' => $alpha->id]);
        $this->get('/app')->assertSee('Beta')->assertDontSee('Alpha');
        // Pointing one of Beta's own records at Alpha's guest is refused by validation.
        $this->back();
        $t = $this->property->today();
        $this->post('/app/reservations', ['guest_id' => $r->guest_id, 'arrival' => $t->toDateString(), 'departure' => $t->addDay()->toDateString(), 'rooms' => [['room_type_id' => $this->type->id, 'adults' => 1]], 'currency' => 'RWF', 'status' => 'confirmed', 'source' => 'direct', 'idempotency_key' => 'q'])->assertSessionHasErrors('guest_id');

        $tok = $this->owner->createToken('t', ["tenant:{$this->tenant->id}"])->plainTextToken;
        $forged = $this->owner->createToken('t', ["tenant:{$alpha->id}"])->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($tok)->getJson("/api/v1/reservations/{$r->id}")->assertNotFound();
        $this->withToken($tok)->getJson('/api/v1/reservations')->assertOk()->assertJsonCount(0, 'data');
        auth()->forgetGuards();
        $this->withToken($forged)->getJson('/api/v1/reservations')->assertForbidden();

        $this->back();
        $e2 = ExportJob::create(['user_id' => $this->owner->id, 'report' => 'reservations', 'format' => 'csv', 'params' => []]);
        BuildExport::dispatchSync($this->tenant->id, $e2->id);
        $this->back();
        $csv = Storage::get($e2->refresh()->path);
        $this->assertStringContainsString('Reference', $csv);
        $this->assertStringNotContainsString($r->reference.',', $csv);
        // A job carrying the wrong tenant id finds nothing.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        BuildExport::dispatchSync($this->tenant->id, $exp->id);
    }

    public function test_api_books_once_per_idempotency_key(): void
    {
        $this->hotel();
        $tok = $this->owner->createToken('t', ["tenant:{$this->tenant->id}"])->plainTextToken;
        $d = $this->property->today();
        $body = ['property_id' => $this->property->id, 'arrival' => $d->toDateString(), 'departure' => $d->addDay()->toDateString(), 'rooms' => [['room_type_id' => $this->type->id, 'adults' => 1]], 'guest' => ['first_name' => 'Api', 'last_name' => 'Guest']];
        auth()->forgetGuards();
        $this->withToken($tok)->postJson('/api/v1/reservations', $body)->assertStatus(422);
        $a = $this->withToken($tok)->postJson('/api/v1/reservations', $body, ['Idempotency-Key' => 'one'])->assertCreated()->json('data.id');
        $this->assertSame($a, $this->withToken($tok)->postJson('/api/v1/reservations', $body, ['Idempotency-Key' => 'one'])->assertOk()->json('data.id'));
        $this->withToken($tok)->getJson("/api/v1/availability?room_type_id={$this->type->id}&arrival={$d->toDateString()}&departure={$d->addDay()->toDateString()}")->assertOk()->assertJsonPath('available', 1);
    }

    public function test_login_lockout_two_step_and_session_rules(): void
    {
        $this->hotel();
        auth()->forgetGuards();
        $this->flushSession();
        $u = $this->owner;
        for ($i = 0; $i < 5; $i++) { Cache::flush(); $this->post('/login', ['email' => $u->email, 'password' => 'nope']); }
        Cache::flush();
        $this->post('/login', ['email' => $u->email, 'password' => 'Password123'])->assertSessionHasErrors('email');
        $this->travel(6)->minutes();
        $g = new \PragmaRX\Google2FA\Google2FA;
        $u->refresh()->forceFill(['two_factor_secret' => $k = $g->generateSecretKey(32), 'two_factor_confirmed_at' => now()])->save();
        $this->post('/login', ['email' => $u->email, 'password' => 'Password123'])->assertRedirect('/two-step');
        $this->assertGuest('web');
        $this->get('/app')->assertRedirect('/login');
        $this->post('/two-step', ['code' => '000000'])->assertSessionHasErrors('code');
        $code = $g->getCurrentOtp($k);
        $this->post('/two-step', ['code' => $code])->assertRedirect();
        $this->assertAuthenticated('web');
        $this->assertFalse($u->refresh()->verifyTwoFactor($code)); // a code works once
        $this->get('/platform')->assertRedirect('/platform/login');
    }

    public function test_purchasing_stock_and_supplier_payment(): void
    {
        $this->hotel();
        $w = Warehouse::create(['property_id' => $this->property->id, 'name' => 'Store']);
        $i = InventoryItem::create(['sku' => 'S', 'name' => 'Soap']);
        $sup = Supplier::create(['name' => 'Supplier']);
        $svc = app(InventoryService::class);
        $svc->move($i, $w, 10, 'opening', ['unit_cost' => 100]);
        $po = $svc->order(['supplier_id' => $sup->id, 'warehouse_id' => $w->id, 'currency' => 'RWF', 'lines' => [['inventory_item_id' => $i->id, 'quantity' => 30, 'unit_cost' => 200]]]);
        $l = $po->lines->first();
        try { $svc->receive($po, [$l->id => 5]); $this->fail('Received before approval'); } catch (DomainException) {}
        $svc->decideOrder($po, true);
        $svc->receive($po, [$l->id => 30]);
        $this->assertSame(0, Money::cmp($i->refresh()->average_cost, 175));
        $this->assertSame('received', $po->refresh()->status);
        $b = $svc->bill(['supplier_id' => $sup->id, 'purchase_order_id' => $po->id, 'number' => 'A1', 'invoice_date' => now()->toDateString(), 'due_on' => now()->toDateString(), 'currency' => 'RWF', 'net' => 6000, 'tax' => 1080]);
        $svc->payBill($b, 7080, \App\Models\BankAccount::where(['kind' => 'bank', 'currency' => 'RWF'])->value('id'));
        $this->assertSame('paid', $b->refresh()->status);
        try { $svc->move($i, $w, -41, 'issue'); $this->fail('Issued more than held'); } catch (DomainException) {}
        $svc->count($i, $w, 38);
        $grni = collect(app(\App\Services\LedgerService::class)->trialBalance(null, '2100-01-01'))->first(fn ($r) => $r['account']->key === 'grni');
        $this->assertTrue(Money::isZero($grni['balance']));
        $this->assertBooksBalance();
    }

    public function test_messages_respect_status_and_consent(): void
    {
        $this->hotel();
        $r = $this->book(1);
        $this->assertSame(1, MessageLog::where('status', 'queued')->count());
        app(ReservationService::class)->cancel($r, 'x');
        $this->artisan('erp:minute');
        $this->back();
        $this->assertSame('skipped', MessageLog::where('automation_id', \App\Models\Automation::where('event', 'reservation.confirmed')->value('id'))->value('status'));
        $this->assertSame('sent', MessageLog::where('automation_id', \App\Models\Automation::where('event', 'reservation.cancelled')->value('id'))->value('status'));
    }

    public function test_bank_import_matches_once(): void
    {
        $this->hotel();
        $a = \App\Models\BankAccount::where(['kind' => 'bank', 'currency' => 'RWF'])->first();
        app(\App\Services\PaymentService::class)->receive($this->book(1)->folio, 'bank', 'RWF', 60500);
        $csv = "date,description,amount,reference\n".now()->toDateString().",Transfer,60500,X1\n".now()->toDateString().",Bank fee,-500,\n";
        $up = fn () => $this->post("/app/bank/{$a->id}/import", ['file' => UploadedFile::fake()->createWithContent('s.csv', $csv)]);
        $up()->assertSessionHas('ok', '2 lines added, 0 already there, 1 matched automatically.');
        $up()->assertSessionHas('ok', '0 lines added, 2 already there, 0 matched automatically.');
    }

    public function test_audit_trail_detects_tampering_and_hides_secrets(): void
    {
        $this->hotel();
        \App\Models\Guest::create(['first_name' => 'S', 'last_name' => 'G', 'id_number' => 'PASSPORT-9']);
        $this->artisan('audit:verify')->assertExitCode(0);
        $this->assertSame(0, DB::table('audit_logs')->where('changes', 'like', '%PASSPORT-9%')->count());
        $this->assertStringNotContainsString('PASSPORT-9', (string) DB::table('guests')->where('first_name', 'S')->value('id_number'));
        DB::table('audit_heads')->where('chain', $this->tenant->id)->update(['hash' => str_repeat('a', 64)]);
        $this->artisan('audit:verify')->assertExitCode(1);
    }

    public function test_all_reports_export_in_every_format(): void
    {
        $this->hotel();
        $this->inHouse();
        foreach (array_keys(\App\Services\ReportService::LIST) as $k) foreach (['csv', 'xlsx', 'pdf'] as $f) {
            $e = ExportJob::create(['user_id' => $this->owner->id, 'report' => $k, 'format' => $f, 'params' => []]);
            BuildExport::dispatchSync($this->tenant->id, $e->id);
            $this->assertSame('ready', $e->refresh()->status, "$k $f {$e->error}");
        }
        $this->assertSame("'=1+1", \App\Services\ExportService::safe('=1+1'));
    }
}
