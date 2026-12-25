<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Automation;
use App\Models\BankAccount;
use App\Models\Department;
use App\Models\Membership;
use App\Models\MessageTemplate;
use App\Models\Plan;
use App\Models\Property;
use App\Models\Role;
use App\Models\Tax;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Permissions;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OnboardingService
{
    /** Creates a complete, isolated workspace: roles, chart of accounts, cash accounts, taxes, templates, first property, subscription. */
    public function create(User $owner, array $d, Plan $plan, string $interval = 'monthly', ?string $promo = null): Tenant
    {
        return DB::transaction(function () use ($owner, $d, $plan, $interval, $promo) {
            $slug = Str::slug($d['name']) ?: 'hotel';
            for ($i = 2, $s = $slug; Tenant::where('slug', $s)->exists(); $i++) $s = "$slug-$i";
            $t = Tenant::create(['name' => $d['name'], 'slug' => $s, 'country' => $d['country'], 'currency' => $d['currency'], 'timezone' => $d['timezone'], 'locale' => $d['locale'] ?? 'en', 'email' => $d['email'] ?? $owner->email, 'phone' => $d['phone'] ?? null,
                'settings' => ['currencies' => array_values(array_unique([$d['currency'], 'USD', 'EUR'])), 'prices_include_tax' => true]]);
            app(SubscriptionService::class)->start($t, $plan, $interval, $promo);
            Tenancy::current()->run($t, function () use ($owner, $d, $t) {
                foreach (Permissions::roles() as $name => $perms) Role::create(['name' => $name, 'permissions' => $perms, 'is_system' => true]);
                Membership::create(['user_id' => $owner->id, 'role_id' => Role::where('name', 'Organization Owner')->value('id')]);
                foreach (LedgerService::CHART as [$code, $name, $type, $key]) Account::create(compact('code', 'name', 'type', 'key'));
                foreach ($t->currencies() as $c) $this->cashAccounts($c, $c === $t->currency);
                foreach (['Front Office', 'Housekeeping', 'Food and Beverage', 'Maintenance', 'Administration'] as $x) Department::create(['name' => $x]);
                if ($t->country === 'RW') {
                    Tax::create(['name' => 'VAT 18%', 'code' => 'VAT', 'rate' => 18, 'applies_to' => 'all', 'fiscal_code' => 'B']);
                    Tax::create(['name' => 'Tourism tax 3%', 'code' => 'TOUR', 'rate' => 3, 'applies_to' => 'accommodation', 'effective_from' => '2025-07-01']);
                }
                $this->templates();
                Property::create(['name' => $d['property_name'] ?? $d['name'], 'code' => strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $d['property_name'] ?? $d['name']) ?: 'MAIN', 0, 4)), 'slug' => Str::slug($d['property_name'] ?? $d['name']) ?: 'main', 'type' => $d['property_type'] ?? 'hotel', 'currency' => $t->currency, 'timezone' => $t->timezone, 'country' => $t->country, 'email' => $t->email, 'phone' => $t->phone]);
            });
            return $t;
        });
    }

    public function cashAccounts(string $currency, bool $primary): void
    {
        foreach (['cash' => ['1000', 'Cash'], 'bank' => ['1010', 'Bank'], 'mobile' => ['1020', 'Mobile money']] as $kind => [$code, $label]) {
            if (! $primary && $kind === 'mobile') continue;
            if (BankAccount::where(['kind' => $kind, 'currency' => $currency])->exists()) continue;
            $acct = $primary ? Account::where('key', $kind)->first() : Account::firstOrCreate(['code' => "$code-$currency"], ['name' => "$label $currency", 'type' => 'asset']);
            BankAccount::create(['account_id' => $acct->id, 'name' => "$label $currency", 'kind' => $kind, 'currency' => $currency]);
        }
    }

    private function templates(): void
    {
        $rows = [
            ['Booking confirmation', 'reservation.confirmed', 0, 'Booking {reference} confirmed', "Dear {guest_name},\n\nYour booking {reference} at {property} is confirmed.\nArrival: {arrival} from {check_in_time}\nDeparture: {departure} by {check_out_time}\nTotal: {total}\n\nView it here: {booking_link}"],
            ['Pre-arrival reminder', 'reservation.pre_arrival', 0, 'See you tomorrow at {property}', "Dear {guest_name},\n\nWe look forward to welcoming you tomorrow. Check-in opens at {check_in_time}."],
            ['Welcome and room PIN', 'stay.checked_in', 0, 'Welcome to {property}', "Welcome {guest_name}!\n\nYou are in room {room}. Scan the QR code in your room and enter PIN {pin} to order food or ask for anything."],
            ['Payment receipt', 'payment.received', 0, 'Payment received', "Dear {guest_name},\n\nWe received {amount} for booking {reference}. Thank you."],
            ['Check-out reminder', 'stay.checkout_due', 0, 'Checking out today', "Good morning {guest_name},\n\nCheck-out is at {check_out_time}. Your balance is {balance}. Need more time? Ask reception."],
            ['Thank you', 'stay.checked_out', 120, 'Thank you for staying with us', "Dear {guest_name},\n\nThank you for staying at {property}. We would love to hear how it went: {booking_link}"],
            ['Cancellation notice', 'reservation.cancelled', 0, 'Booking {reference} cancelled', "Dear {guest_name},\n\nYour booking {reference} at {property} has been cancelled."],
        ];
        foreach ($rows as [$name, $event, $delay, $subject, $body]) {
            $m = MessageTemplate::create(compact('name', 'subject', 'body'));
            Automation::create(['message_template_id' => $m->id, 'name' => $name, 'event' => $event, 'delay_minutes' => $delay]);
        }
    }
}
