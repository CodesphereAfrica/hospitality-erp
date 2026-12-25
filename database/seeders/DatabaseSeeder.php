<?php

namespace Database\Seeders;

use App\Models\Currency;
use App\Models\Plan;
use App\Models\StatutoryRule;
use App\Support\Permissions;
use Illuminate\Database\Seeder;

/** Reference data every installation needs. Safe to run again. Demo data is in DemoSeeder. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([['RWF', 'Rwandan Franc', 'FRw', 0], ['USD', 'United States Dollar', '$', 2], ['EUR', 'Euro', '€', 2], ['GBP', 'Pound Sterling', '£', 2], ['KES', 'Kenyan Shilling', 'KSh', 2], ['UGX', 'Ugandan Shilling', 'USh', 0], ['TZS', 'Tanzanian Shilling', 'TSh', 2], ['BIF', 'Burundian Franc', 'FBu', 0], ['ZAR', 'South African Rand', 'R', 2], ['NGN', 'Nigerian Naira', '₦', 2], ['XOF', 'West African CFA Franc', 'CFA', 0], ['AED', 'UAE Dirham', 'AED', 2], ['JPY', 'Japanese Yen', '¥', 0], ['KWD', 'Kuwaiti Dinar', 'KD', 3]] as [$code, $name, $symbol, $decimals]) {
            Currency::firstOrCreate(compact('code'), compact('name', 'symbol', 'decimals'));
        }

        $all = array_keys(Permissions::FEATURES);
        $prices = fn ($m) => ['USD' => ['monthly' => "$m.00", 'quarterly' => (string) ($m * 3 * 0.95), 'semiannual' => (string) ($m * 6 * 0.9), 'annual' => ($m * 10).'.00']];
        foreach ([
            ['starter', 'Starter', 'One small guest house: bookings, front desk and invoices', 29, ['properties' => 1, 'rooms' => 15, 'users' => 5, 'employees' => 10, 'reservations_month' => 300, 'messages_month' => 500, 'storage_mb' => 500], ['website', 'automation']],
            ['professional', 'Professional', 'Adds the restaurant, guest portal and seasonal rates', 79, ['properties' => 1, 'rooms' => 50, 'users' => 20, 'employees' => 50, 'reservations_month' => 2000, 'messages_month' => 5000, 'storage_mb' => 5000], ['website', 'automation', 'pos', 'guest_portal', 'revenue', 'inventory', 'integrations', 'exports']],
            ['business', 'Business', 'Adds accounting and payroll for a full hotel', 179, ['properties' => 5, 'rooms' => 250, 'users' => 100, 'employees' => 300, 'reservations_month' => 10000, 'messages_month' => 20000, 'storage_mb' => 20000], $all],
            ['enterprise', 'Enterprise', 'Hotel groups with several properties', 449, ['properties' => null, 'rooms' => null, 'users' => null, 'employees' => null, 'reservations_month' => null, 'messages_month' => 100000, 'storage_mb' => 100000], $all],
        ] as $i => [$code, $name, $description, $m, $limits, $features]) {
            Plan::firstOrCreate(compact('code'), compact('name', 'description', 'limits', 'features') + ['prices' => $prices($m), 'sort' => $i]);
        }

        // Rwanda. Pension steps: Presidential Order 086/01 of 12/12/2024 (12% to 2026, then +2 points a year to 20% in 2030).
        foreach (['2025-01-01' => 6, '2027-01-01' => 7, '2028-01-01' => 8, '2029-01-01' => 9, '2030-01-01' => 10] as $from => $pension) {
            StatutoryRule::updateOrCreate(['country' => 'RW', 'effective_from' => $from], ['label' => 'Rwanda from '.$from, 'source' => 'Presidential Order 086/01 of 12/12/2024; PwC Tax Summaries (Rwanda), reviewed 2026', 'config' => [
                'income_tax' => [['from' => 0, 'to' => 60000, 'rate' => 0], ['from' => 60000, 'to' => 100000, 'rate' => 10], ['from' => 100000, 'to' => 200000, 'rate' => 20], ['from' => 200000, 'to' => null, 'rate' => 30]],
                'contributions' => [
                    ['code' => 'pension', 'name' => 'RSSB pension', 'employee' => $pension, 'employer' => $pension, 'base' => 'gross'],
                    ['code' => 'maternity', 'name' => 'RSSB maternity leave', 'employee' => 0.3, 'employer' => 0.3, 'base' => 'gross'],
                    ['code' => 'hazards', 'name' => 'RSSB occupational hazards', 'employee' => 0, 'employer' => 2, 'base' => 'gross'],
                ],
                'net_contributions' => [['code' => 'cbhi', 'name' => 'Community health insurance (CBHI)', 'employee' => 0.5]],
            ]]);
        }
    }
}
