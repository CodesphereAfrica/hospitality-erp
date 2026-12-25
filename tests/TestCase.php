<?php

namespace Tests;

use App\Models\BankAccount;
use App\Models\Guest;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OnboardingService;
use App\Services\ReservationService;
use App\Support\Tenancy;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Auth;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected bool $seed = true;
    protected string $seeder = DatabaseSeeder::class;
    protected Tenant $tenant;
    protected User $owner;
    protected Property $property;
    protected RoomType $type;

    /** A hotel with one room type and $rooms rooms; leaves its tenant context active and its owner signed in. */
    protected function hotel(string $name = 'Kivu View', int $rooms = 2, string $country = 'RW', string $currency = 'RWF', string $plan = 'business'): Tenant
    {
        $this->owner = User::create(['name' => "$name Owner", 'email' => strtolower(str_replace(' ', '', $name)).'@example.com', 'password' => 'Password123']);
        $this->owner->markEmailAsVerified();
        $this->tenant = app(OnboardingService::class)->create($this->owner, ['name' => $name, 'country' => $country, 'currency' => $currency, 'timezone' => 'Africa/Kigali'], Plan::where('code', $plan)->first());
        $this->tenant->update(['settings' => ['allow_self_approval' => true] + $this->tenant->settings]);
        $this->actAs($this->owner);
        $this->property = Property::first();
        $this->type = RoomType::create(['property_id' => $this->property->id, 'name' => 'Deluxe', 'code' => 'DLX', 'base_rate' => $currency === 'RWF' ? 60500 : 100]);
        for ($i = 1; $i <= $rooms; $i++) Room::create(['property_id' => $this->property->id, 'room_type_id' => $this->type->id, 'number' => (string) (100 + $i)]);
        return $this->tenant;
    }

    protected function actAs(User $u, ?Tenant $t = null): static
    {
        $t ??= $this->tenant;
        $m = Tenancy::current()->unscoped(fn () => Membership::with(['role' => fn ($q) => $q->withoutGlobalScopes()])->where(['tenant_id' => $t->id, 'user_id' => $u->id])->first());
        Auth::guard('web')->setUser($u);
        Tenancy::current()->set($t->load('subscription.plan'), $m);
        return $this->actingAs($u)->withSession(['tenant_id' => $t->id, 'auth.password_confirmed_at' => now()->unix()]);
    }

    protected function staff(string $role, ?array $properties = null): User
    {
        $u = User::create(['name' => $role, 'email' => strtolower(preg_replace('/\W/', '', $role)).uniqid().'@example.com', 'password' => 'Password123']);
        Membership::create(['user_id' => $u->id, 'role_id' => Role::where('name', $role)->value('id'), 'property_ids' => $properties]);
        return $u;
    }

    protected function guest(string $first = 'Aline'): Guest { return Guest::create(['first_name' => $first, 'last_name' => 'Uwase', 'email' => strtolower($first).'@guest.test', 'phone' => '250788000000']); }

    protected function book(int $nights = 2, array $o = []): Reservation
    {
        $t = $this->property->today();
        return app(ReservationService::class)->create($o + ['property_id' => $this->property->id, 'guest' => $this->guest(), 'arrival' => $t->toDateString(), 'departure' => $t->addDays($nights)->toDateString(), 'rooms' => [['room_type_id' => $this->type->id, 'adults' => 1, 'room_id' => $o['room_id'] ?? null]]]);
    }

    protected function assertBooksBalance(): void
    {
        $s = \App\Models\JournalLine::selectRaw('sum(debit) d, sum(credit) c')->first();
        $this->assertSame((string) $s->d, (string) $s->c, 'Ledger out of balance');
        $x = app(\App\Services\LedgerService::class)->statements('2000-01-01', '2100-01-01');
        $this->assertSame(0, \App\Support\Money::cmp($x['total_assets'], $x['total_liabilities_equity']), 'Balance sheet does not balance');
    }
}
