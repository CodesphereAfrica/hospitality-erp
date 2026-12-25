<?php

namespace Database\Seeders;

use App\Models\Guest;
use App\Models\Membership;
use App\Models\Property;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\ReservationService;
use App\Services\StayService;
use App\Support\Tenancy;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;

/** Adds a second demo guest house in another town, with a receptionist who can only see that one. Safe to run on an existing demo. */
class SecondPropertyDemoSeeder extends Seeder
{
    public function run(): void
    {
        $owner = User::where('email', 'owner@demo.test')->first();
        if (app()->isProduction() || ! $owner || User::where('email', 'kigali@demo.test')->exists()) return;
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        $m = Tenancy::current()->unscoped(fn () => Membership::with(['role' => fn ($q) => $q->withoutGlobalScopes(), 'tenant.subscription.plan'])->where('user_id', $owner->id)->first());
        Tenancy::current()->set($m->tenant, $m);
        Auth::guard('web')->setUser($owner);
        $p = Property::create(['name' => 'Imisozi City Guest House', 'code' => 'KGL', 'slug' => 'imisozi-city-guest-house', 'type' => 'guesthouse', 'currency' => 'RWF', 'timezone' => 'Africa/Kigali', 'country' => 'RW', 'city' => 'Kigali', 'address' => 'Hill Street 4 (fictional)', 'website_enabled' => true, 'description' => 'A small guest house in the city, close to shops and offices.']);
        $t = RoomType::create(['property_id' => $p->id, 'name' => 'City Double', 'code' => 'CTY', 'base_rate' => 45000, 'amenities' => 'Desk, Shower, Wi-Fi']);
        foreach (range(1, 6) as $i) Room::create(['property_id' => $p->id, 'room_type_id' => $t->id, 'number' => "K$i", 'floor' => $i > 3 ? '2' : '1']);
        $u = User::create(['name' => 'Yves Mugisha', 'email' => 'kigali@demo.test', 'password' => DemoSeeder::password()]);
        $u->markEmailAsVerified();
        Membership::create(['user_id' => $u->id, 'role_id' => Role::where('name', 'Receptionist')->value('id'), 'property_ids' => [$p->id]]);
        $today = $p->today();
        foreach (Guest::limit(4)->get() as $i => $g) {
            $r = app(ReservationService::class)->create(['property_id' => $p->id, 'guest' => $g, 'arrival' => $today->addDays($i > 1 ? $i : 0)->toDateString(), 'departure' => $today->addDays($i + 2)->toDateString(), 'source' => ['walk_in', 'phone', 'website', 'direct'][$i], 'rooms' => [['room_type_id' => $t->id, 'adults' => 1]]]);
            if ($i < 2) {
                app(PaymentService::class)->receive($r->folio, 'cash', 'RWF', 45000);
                app(StayService::class)->checkIn($r->rooms->first(), Room::where('property_id', $p->id)->where('status', 'ready')->first());
            }
        }
        \App\Models\MessageLog::where('status', 'queued')->update(['status' => 'skipped', 'error' => 'Demo data']);
        $this->command?->info('Second demo property added. Its receptionist signs in as kigali@demo.test.');
    }
}
