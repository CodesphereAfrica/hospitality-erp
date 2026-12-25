<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\Guest;
use App\Models\HousekeepingTask;
use App\Models\InventoryItem;
use App\Models\LoyaltyTier;
use App\Models\Membership;
use App\Models\MenuIngredient;
use App\Models\MenuItem;
use App\Models\Outlet;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\RateRule;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\HousekeepingService;
use App\Services\InventoryService;
use App\Services\OnboardingService;
use App\Services\PaymentService;
use App\Services\PosService;
use App\Services\ReservationService;
use App\Services\StayService;
use App\Support\Money;
use App\Support\Tenancy;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

/** A fictional hotel with a month of activity, played through the real services so every ledger entry is genuine. Never run in production. */
class DemoSeeder extends Seeder
{
    public const DEFAULT_PASSWORD = 'Demo-hotel-2026';

    /** Set DEMO_PASSWORD in .env before giving a demo to anyone: the default is written in the documentation. */
    public static function password(): string { return config('erp.demo_password') ?: self::DEFAULT_PASSWORD; }

    public function run(): void
    {
        if (app()->isProduction()) { $this->command?->error('Demo data is not for production.'); return; }
        if (User::where('email', 'owner@demo.test')->exists()) return;
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        mt_srand(7);
        // With a shared demo password, the platform administrator gets a separate random one, so a client can never use it.
        $admin = config('erp.demo_password') ? \Illuminate\Support\Str::password(16, symbols: false) : self::DEFAULT_PASSWORD;
        PlatformAdmin::create(['name' => 'Platform Admin', 'email' => 'admin@demo.test', 'password' => $admin, 'is_active' => true]);
        $end = Carbon::now()->setTimezone('Africa/Kigali')->setTime(10, 0)->utc();
        Carbon::setTestNow($end->copy()->subDays(30));
        \Carbon\CarbonImmutable::setTestNow($end->copy()->subDays(30));

        $owner = User::create(['name' => 'Diane Mukamana', 'email' => 'owner@demo.test', 'password' => self::password()]);
        $owner->markEmailAsVerified();
        $t = app(OnboardingService::class)->create($owner, ['name' => 'Imisozi Lakeside Guest House', 'country' => 'RW', 'currency' => 'RWF', 'timezone' => 'Africa/Kigali', 'phone' => '+250 700 000 000'], Plan::where('code', 'business')->first());
        $t->subscription->update(['trial_ends_at' => $end->copy()->addDays(14)]);
        $t->update(['address' => 'Lake Road 12 (fictional)', 'city' => 'Rubavu', 'settings' => ['allow_self_approval' => true, 'loyalty_spend_per_point' => 1000, 'loyalty_point_value' => 10] + $t->settings]);
        $m = Tenancy::current()->unscoped(fn () => Membership::with(['role' => fn ($q) => $q->withoutGlobalScopes()])->where('user_id', $owner->id)->first());
        Tenancy::current()->set($t->fresh('subscription.plan'), $m);
        Auth::guard('web')->setUser($owner);

        foreach (['Receptionist' => ['Eric Habimana', 'reception@demo.test'], 'Housekeeping Supervisor' => ['Chantal Uwera', 'housekeeping@demo.test'], 'Restaurant Manager' => ['Patrick Nkusi', 'restaurant@demo.test'], 'Finance Manager' => ['Grace Ingabire', 'finance@demo.test']] as $role => [$n, $e]) {
            $u = User::create(['name' => $n, 'email' => $e, 'password' => self::password()]);
            $u->markEmailAsVerified();
            Membership::create(['user_id' => $u->id, 'role_id' => Role::where('name', $role)->value('id')]);
        }
        $p = Property::first();
        $p->update(['website_enabled' => true, 'late_checkout_fee' => 20000, 'city' => 'Rubavu', 'address' => 'Lake Road 12 (fictional)', 'wifi_name' => 'Imisozi-Guest', 'wifi_password' => 'lakeside', 'type' => 'guesthouse', 'description' => "A quiet guest house on the lake shore, with a garden restaurant and rooms that face the water.", 'policies' => "Breakfast is served from 06:30 to 10:00.\nThe garden closes at 22:00.", 'emergency_contacts' => "Reception: dial 0\nPolice: 112\nAmbulance: 912", 'local_info' => "Public beach, 10 minutes on foot.\nHot springs, 20 minutes by car."]);
        foreach ([['USD', 1455], ['EUR', 1690]] as [$c, $r]) ExchangeRate::create(['from_currency' => $c, 'to_currency' => 'RWF', 'rate' => $r, 'effective_on' => now()->toDateString(), 'source' => 'demo figure']);
        $types = [];
        foreach ([['Garden Double', 'GDN', 'double', 65000, 2, 8, 'Garden view, Desk, Shower'], ['Lake Deluxe', 'LKD', 'deluxe', 95000, 2, 6, 'Lake view, Balcony, Bath'], ['Family Suite', 'FAM', 'suite', 150000, 4, 2, 'Two bedrooms, Lake view, Kitchenette']] as $i => [$n, $c, $cat, $rate, $ad, $count, $am]) {
            $types[$i] = RoomType::create(['property_id' => $p->id, 'name' => $n, 'code' => $c, 'category' => $cat, 'base_rate' => $rate, 'extra_bed_rate' => 15000, 'max_adults' => $ad, 'max_children' => 2, 'max_occupancy' => $ad + 2, 'extra_beds' => 1, 'amenities' => $am]);
            for ($k = 1; $k <= $count; $k++) Room::create(['property_id' => $p->id, 'room_type_id' => $types[$i]->id, 'number' => (string) (($i + 1) * 100 + $k), 'floor' => (string) ($i + 1)]);
        }
        $plans = [RatePlan::create(['property_id' => $p->id, 'name' => 'Bed and breakfast', 'code' => 'BB', 'meal_plan' => 'bed_and_breakfast', 'adjust_type' => 'fixed', 'adjust_value' => 8000, 'cancel_fee_percent' => 50]), RatePlan::create(['property_id' => $p->id, 'name' => 'Saver, no refund', 'code' => 'NRF', 'adjust_value' => -12, 'is_refundable' => false, 'deposit_percent' => 100]), null];
        RateRule::create(['property_id' => $p->id, 'name' => 'Weekend', 'season' => 'weekend', 'starts_on' => now()->toDateString(), 'ends_on' => now()->addYear()->toDateString(), 'weekdays' => [5, 6], 'adjust_value' => 10, 'status' => 'approved']);
        RateRule::create(['property_id' => $p->id, 'name' => 'Festive season', 'season' => 'festive', 'starts_on' => $end->copy()->addDays(2)->toDateString(), 'ends_on' => $end->copy()->addDays(12)->toDateString(), 'adjust_value' => 20, 'status' => 'pending']);
        $co = Company::create(['name' => 'Umuseke Consulting (demo)', 'tax_id' => '000000000', 'credit_limit' => 5000000]);
        foreach ([['Bronze', 0, 1], ['Silver', 500, 1.25], ['Gold', 2000, 1.5]] as [$n, $mp, $x]) LoyaltyTier::create(['name' => $n, 'min_points' => $mp, 'multiplier' => $x]);

        $store = Warehouse::create(['property_id' => $p->id, 'name' => 'Main store']);
        $inv = app(InventoryService::class);
        $items = [];
        foreach ([['TIL', 'Tilapia', 'food', 'kg', 40, 5200, 10], ['BRO', 'Goat meat', 'food', 'kg', 30, 6500, 8], ['PLA', 'Plantain', 'food', 'kg', 60, 700, 15], ['BEE', 'Beer, bottle', 'beverage', 'bottle', 240, 900, 48], ['SOD', 'Soda, bottle', 'beverage', 'bottle', 240, 450, 48], ['SOA', 'Guest soap', 'toiletries', 'piece', 40, 250, 100], ['DET', 'Detergent', 'cleaning', 'litre', 25, 1800, 10]] as [$sku, $n, $cat, $unit, $q, $cost, $re]) {
            $items[$sku] = InventoryItem::create(['sku' => $sku, 'name' => $n, 'category' => $cat, 'unit' => $unit, 'reorder_level' => $re]);
            $inv->move($items[$sku], $store, $q, 'opening', ['unit_cost' => $cost]);
        }
        Supplier::create(['name' => 'Lake Fresh Supplies (demo)', 'phone' => '+250 700 000 001']);
        $out = Outlet::create(['property_id' => $p->id, 'warehouse_id' => $store->id, 'name' => 'Garden Restaurant', 'service_charge_percent' => 5, 'room_delivery_fee' => 1000]);
        $menu = [];
        foreach ([['Mains', 'Grilled tilapia', 'With plantain and vegetables', 12000, 'kitchen', 'Extra plantain=1500, No chilli=0', ['TIL' => 0.4, 'PLA' => 0.25]], ['Mains', 'Goat brochettes', 'Three skewers with plantain', 9000, 'kitchen', null, ['BRO' => 0.3, 'PLA' => 0.25]], ['Starters', 'Garden salad', null, 4500, 'kitchen', null, []], ['Drinks', 'Beer', '650 ml', 2500, 'bar', null, ['BEE' => 1]], ['Drinks', 'Soda', '330 ml', 1200, 'bar', null, ['SOD' => 1]], ['Drinks', 'African tea', null, 2000, 'bar', 'Extra ginger=0', []]] as [$cat, $n, $desc, $price, $st, $mods, $rec]) {
            $menu[] = $x = MenuItem::create(['outlet_id' => $out->id, 'category' => $cat, 'name' => $n, 'description' => $desc, 'price' => $price, 'station' => $st, 'modifiers' => $mods]);
            foreach ($rec as $s => $q) MenuIngredient::create(['menu_item_id' => $x->id, 'inventory_item_id' => $items[$s]->id, 'quantity' => $q]);
        }
        foreach ([['E001', 'Eric', 'Habimana', 'Receptionist', 280000], ['E002', 'Chantal', 'Uwera', 'Housekeeping supervisor', 320000], ['E003', 'Patrick', 'Nkusi', 'Restaurant manager', 450000], ['E004', 'Grace', 'Ingabire', 'Finance manager', 700000], ['E005', 'Olive', 'Mutesi', 'Room attendant', 150000]] as [$code, $f, $l, $pos, $sal]) Employee::create(['code' => $code, 'first_name' => $f, 'last_name' => $l, 'position' => $pos, 'basic_salary' => $sal, 'transport_allowance' => 30000, 'property_id' => $p->id, 'hired_on' => now()->subYear()->toDateString()]);

        $names = [['Aline', 'Uwase', 'RW'], ['James', 'Otieno', 'KE'], ['Sophie', 'Laurent', 'FR'], ['Claude', 'Bizimana', 'RW'], ['Maria', 'Schmidt', 'DE'], ['Peter', 'Okello', 'UG'], ['Esther', 'Umutoni', 'RW'], ['Daniel', 'Carter', 'US'], ['Fatima', 'Hassan', 'TZ'], ['Jean', 'Niyonzima', 'BI'], ['Laura', 'Rossi', 'IT'], ['Samuel', 'Kagabo', 'RW'], ['Ines', 'Gahongayire', 'RW'], ['Tom', 'Baker', 'GB']];
        $guests = array_map(fn ($n, $i) => Guest::create(['first_name' => $n[0], 'last_name' => $n[1], 'nationality' => $n[2], 'email' => strtolower($n[0]).'@guest.test', 'phone' => '+25070000'.str_pad((string) ($i + 10), 4, '0', STR_PAD_LEFT)]), $names, array_keys($names));
        [$res, $stays, $pay, $hk, $pos] = [app(ReservationService::class), app(StayService::class), app(PaymentService::class), app(HousekeepingService::class), app(PosService::class)];
        $sources = ['direct', 'website', 'booking_com', 'phone', 'walk_in', 'corporate', 'website', 'booking_com'];

        for ($day = 30; $day >= 0; $day--) {
            $now = $end->copy()->subDays($day);
            Carbon::setTestNow($now); \Carbon\CarbonImmutable::setTestNow($now);
            $today = $p->today();
            foreach (\App\Models\Stay::where('status', 'active')->get() as $s) {
                $stays->postNights($s, $today->toDateString());
                if ($s->reservationRoom->departure->toDateString() > $today->toDateString()) continue;
                if ($day === 0) continue; // leave today's departures for the visitor to try
                $stays->prepareCheckout($s);
                $f = $s->folio->fresh();
                $corp = $f->company_id && mt_rand(0, 1);
                if (! $corp && Money::cmp($f->balance(), 0) > 0) $pay->receive($f, ['cash', 'card', 'mobile'][mt_rand(0, 2)], 'RWF', $f->balance());
                $stays->checkOut($s->fresh(), (bool) $corp);
            }
            if ($day > 0) foreach (HousekeepingTask::where('status', 'pending')->get() as $k) { $hk->start($k); Carbon::setTestNow($now->copy()->addMinutes(mt_rand(20, 45))); $hk->finish($k->fresh(), range(0, 5)); $hk->inspect($k->fresh(), true); Carbon::setTestNow($now); }
            foreach (range(1, mt_rand(1, 3)) as $_) {
                $src = $sources[mt_rand(0, 7)];
                $lead = $day > 4 ? mt_rand(0, 3) : mt_rand(0, 9);
                $a = $today->addDays($lead);
                try {
                    $r = $res->create(['property_id' => $p->id, 'guest' => $guests[mt_rand(0, 13)], 'arrival' => $a->toDateString(), 'departure' => $a->addDays(mt_rand(1, 4))->toDateString(), 'rate_plan_id' => $plans[mt_rand(0, 2)]?->id, 'source' => $src, 'company_id' => $src === 'corporate' ? $co->id : null, 'rooms' => [['room_type_id' => $types[[0, 0, 0, 1, 1, 2][mt_rand(0, 5)]]->id, 'adults' => mt_rand(1, 2)]]]);
                    if (mt_rand(1, 10) === 1 && $lead > 1) $res->cancel($r, 'Plans changed');
                    elseif (mt_rand(1, 3) === 1) $pay->receive($r->folio, 'mobile', 'RWF', Money::round(Money::div($r->total, 2), 'RWF'));
                } catch (\App\Services\DomainException) { /* sold out that day */ }
            }
            foreach (\App\Models\ReservationRoom::with('reservation')->where('status', 'booked')->where('arrival', $today->toDateString())->get() as $i => $rr) {
                if ($day === 0 && $i % 2 === 0) continue;
                $room = app(\App\Services\AvailabilityService::class)->freeRooms($rr->roomType, $rr->arrival->toDateString(), $rr->departure->toDateString(), $rr->id)->firstWhere('status', 'ready');
                if ($room) $stays->checkIn($rr, $room);
            }
            $live = \App\Models\Stay::where('status', 'active')->get();
            foreach (range(1, mt_rand(3, 6)) as $_) {
                $s = $live->isNotEmpty() && mt_rand(0, 2) ? $live->random() : null;
                $o = $pos->place(['outlet' => $out, 'type' => $s && mt_rand(0, 1) ? 'room' : 'dine_in', 'stay' => $s, 'table_name' => (string) mt_rand(1, 12), 'items' => array_map(fn ($_) => ['menu_item_id' => $menu[mt_rand(0, 5)]->id, 'quantity' => mt_rand(1, 2)], range(1, mt_rand(1, 3)))]);
                if ($day === 0 && $_ < 3) continue;
                $s ? $pos->chargeToRoom($o) : $pos->pay($o, ['cash', 'card', 'mobile'][mt_rand(0, 2)]);
                $o->update(['status' => 'served']);
            }
        }
        $hk->report(['property_id' => $p->id, 'room_id' => Room::where('status', 'ready')->where('number', '108')->value('id') ?? Room::where('status', 'ready')->value('id'), 'title' => 'Shower leaks', 'severity' => 'high', 'expected_days' => 2]);
        \App\Models\MessageLog::where('status', 'queued')->update(['status' => 'skipped', 'error' => 'Demo data']);
        Carbon::setTestNow(); \Carbon\CarbonImmutable::setTestNow();
        $this->call(SecondPropertyDemoSeeder::class);
        $this->command?->info("Demo ready.\n  Demo users (owner@demo.test and the others): ".self::password()."\n  Your own platform administrator (admin@demo.test, never share it): $admin");
    }
}
