<?php

namespace App\Support;

class Permissions
{
    public const MODULES = [
        'dashboard' => ['view'],
        'reservations' => ['view', 'manage', 'delete'],
        'frontdesk' => ['view', 'manage'],
        'guests' => ['view', 'manage', 'export', 'identity'],
        'rooms' => ['view', 'manage'],
        'rates' => ['view', 'manage', 'approve'],
        'housekeeping' => ['view', 'manage', 'approve'],
        'maintenance' => ['view', 'manage', 'approve'],
        'pos' => ['view', 'manage', 'approve'],
        'services' => ['view', 'manage'],
        'inventory' => ['view', 'manage'],
        'procurement' => ['view', 'manage', 'approve'],
        'payments' => ['view', 'manage'],
        'refunds' => ['view', 'manage', 'approve'],
        'invoices' => ['view', 'manage', 'reverse'],
        'accounting' => ['view', 'manage', 'approve', 'reverse'],
        'hr' => ['view', 'manage', 'approve'],
        'payroll' => ['view', 'manage', 'approve'],
        'reports' => ['view', 'export'],
        'communication' => ['view', 'manage'],
        'loyalty' => ['view', 'manage'],
        'settings' => ['view', 'manage'],
        'users' => ['view', 'manage'],
        'integrations' => ['view', 'manage'],
        'audit' => ['view'],
        'subscription' => ['view', 'manage'],
        'support' => ['view', 'manage'],
    ];

    public static function all(): array
    {
        $out = [];
        foreach (self::MODULES as $m => $actions) foreach ($actions as $a) $out[] = "$m.$a";
        return $out;
    }

    public static function roles(): array
    {
        $w = function (string ...$patterns) {
            return array_values(array_filter(self::all(), fn ($p) => collect($patterns)->contains(fn ($x) => \Illuminate\Support\Str::is($x, $p))));
        };
        $base = ['dashboard.view', 'support.*'];
        return [
            'Organization Owner' => ['*'],
            'System Administrator' => $w('dashboard.*', 'settings.*', 'users.*', 'integrations.*', 'audit.*', 'support.*', 'rooms.*', 'communication.*', 'subscription.*'),
            'General Manager' => array_values(array_diff(self::all(), ['subscription.manage', 'users.manage'])),
            'Property Manager' => $w(...$base, ...['reservations.*', 'frontdesk.*', 'guests.*', 'rooms.*', 'rates.*', 'housekeeping.*', 'maintenance.*', 'pos.*', 'services.*', 'inventory.*', 'procurement.*', 'payments.*', 'refunds.*', 'invoices.*', 'reports.*', 'hr.view', 'loyalty.*', 'communication.view']),
            'Front Desk Manager' => $w(...$base, ...['reservations.*', 'frontdesk.*', 'guests.*', 'rooms.view', 'rates.view', 'housekeeping.view', 'maintenance.view', 'maintenance.manage', 'services.*', 'payments.*', 'refunds.view', 'refunds.manage', 'invoices.view', 'invoices.manage', 'reports.view', 'loyalty.view']),
            'Receptionist' => $w(...$base, ...['reservations.view', 'reservations.manage', 'frontdesk.*', 'guests.view', 'guests.manage', 'guests.identity', 'rooms.view', 'rates.view', 'housekeeping.view', 'services.*', 'payments.view', 'payments.manage', 'refunds.view', 'refunds.manage', 'invoices.view', 'invoices.manage', 'maintenance.view', 'maintenance.manage']),
            'Accountant' => $w(...$base, ...['accounting.view', 'accounting.manage', 'payments.*', 'invoices.*', 'refunds.view', 'refunds.manage', 'reports.*', 'procurement.view', 'inventory.view']),
            'Finance Manager' => $w(...$base, ...['accounting.*', 'payments.*', 'invoices.*', 'refunds.*', 'reports.*', 'procurement.*', 'inventory.view', 'payroll.view', 'payroll.approve', 'audit.view']),
            'Cashier' => $w(...$base, ...['payments.view', 'payments.manage', 'pos.view', 'pos.manage', 'invoices.view']),
            'Housekeeping Supervisor' => $w(...$base, ...['housekeeping.*', 'rooms.view', 'services.*', 'maintenance.view', 'maintenance.manage', 'inventory.view']),
            'Housekeeping Staff' => $w('housekeeping.view', 'housekeeping.manage', 'services.view', 'maintenance.view'),
            'Maintenance Manager' => $w(...$base, ...['maintenance.*', 'rooms.view', 'inventory.view', 'services.view']),
            'Maintenance Technician' => $w('maintenance.view', 'maintenance.manage'),
            'Restaurant Manager' => $w(...$base, ...['pos.*', 'services.*', 'inventory.*', 'procurement.view', 'procurement.manage', 'reports.view']),
            'Restaurant Staff' => $w('pos.view', 'pos.manage'),
            'Inventory Manager' => $w(...$base, ...['inventory.*', 'procurement.view', 'procurement.manage']),
            'Procurement Officer' => $w(...$base, ...['procurement.view', 'procurement.manage', 'inventory.view']),
            'HR Manager' => $w(...$base, ...['hr.*', 'payroll.view', 'payroll.manage']),
            'Payroll Officer' => $w(...$base, ...['hr.view', 'payroll.view', 'payroll.manage']),
            'Auditor' => array_values(array_filter(self::all(), fn ($p) => (str_ends_with($p, '.view') && $p !== 'payroll.view') || $p === 'reports.export')),
            'Read-only Manager' => array_values(array_filter(self::all(), fn ($p) => str_ends_with($p, '.view') && ! in_array($p, ['payroll.view', 'audit.view']))),
        ];
    }

    /** Plan feature that unlocks each optional module. */
    public const FEATURES = [
        'pos' => 'Restaurant and POS', 'inventory' => 'Inventory and procurement', 'accounting' => 'Accounting',
        'payroll' => 'HR and payroll', 'website' => 'Public booking website', 'guest_portal' => 'QR guest portal',
        'automation' => 'Automated messaging', 'revenue' => 'Seasonal and dynamic pricing', 'integrations' => 'Third-party integrations',
        'exports' => 'Report exports', 'api' => 'API access',
    ];
}
