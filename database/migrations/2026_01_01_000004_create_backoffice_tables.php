<?php

use App\Support\TenantSchema as T;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        T::create('exchange_rates', function (Blueprint $t) {
            $t->char('from_currency', 3);
            $t->char('to_currency', 3);
            $t->decimal('rate', 20, 10);
            $t->date('effective_on');
            $t->string('source')->default('manual');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->index(['tenant_id', 'from_currency', 'to_currency', 'effective_on'], 'fx_lookup');
        });
        T::create('accounts', function (Blueprint $t) {
            $t->string('code', 10);
            $t->string('name');
            $t->string('type'); // asset, liability, equity, income, expense
            $t->string('key')->nullable(); // system role, e.g. guest_ledger
            $t->boolean('is_active')->default(true);
            $t->unique(['tenant_id', 'code']);
            $t->unique(['tenant_id', 'key']);
        });
        T::create('accounting_periods', function (Blueprint $t) {
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('status')->default('open');
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->unique(['tenant_id', 'starts_on']);
        });
        T::create('journal_entries', function (Blueprint $t) {
            $t->string('number', 20);
            $t->date('entry_date');
            $t->string('memo');
            T::ref($t, 'property_id', 'properties', true);
            T::ref($t, 'folio_id', 'folios', true);
            T::ref($t, 'reverses_id', 'journal_entries', true);
            $t->string('source_type')->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->unsignedBigInteger('posted_by')->nullable();
            $t->string('dedupe_key', 120)->nullable();
            $t->unique(['tenant_id', 'number']);
            $t->unique(['tenant_id', 'dedupe_key']);
            $t->unique(['tenant_id', 'reverses_id']);
            $t->index(['tenant_id', 'entry_date']);
        });
        T::create('journal_lines', function (Blueprint $t) {
            T::ref($t, 'journal_entry_id', 'journal_entries');
            T::ref($t, 'account_id', 'accounts');
            T::money($t, 'debit', 'credit');
            $t->char('currency', 3);
            T::money($t, 'currency_amount');
            $t->string('department')->nullable();
            $t->string('memo')->nullable();
        });
        T::create('bank_accounts', function (Blueprint $t) {
            T::ref($t, 'account_id', 'accounts');
            $t->string('name');
            $t->string('kind')->default('bank'); // cash, bank, mobile
            $t->char('currency', 3);
            $t->string('bank_name')->nullable();
            $t->text('bank_account_number')->nullable();
            $t->boolean('is_active')->default(true);
        });
        T::create('bank_lines', function (Blueprint $t) {
            T::ref($t, 'bank_account_id', 'bank_accounts');
            $t->date('posted_on');
            $t->string('description');
            $t->string('reference')->nullable();
            T::money($t, 'amount');
            T::ref($t, 'journal_line_id', 'journal_lines', true);
            $t->char('import_hash', 64);
            $t->unique(['tenant_id', 'bank_account_id', 'import_hash'], 'bank_line_once');
            $t->unique(['tenant_id', 'journal_line_id']);
        });
        T::create('expenses', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties', true);
            T::ref($t, 'account_id', 'accounts');
            T::ref($t, 'supplier_id', 'suppliers', true);
            T::ref($t, 'bank_account_id', 'bank_accounts');
            $t->string('number', 20);
            $t->date('spent_on');
            $t->string('description');
            $t->char('currency', 3);
            T::money($t, 'amount', 'tax');
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
        });
        T::create('budgets', function (Blueprint $t) {
            T::ref($t, 'account_id', 'accounts');
            T::ref($t, 'property_id', 'properties', true);
            $t->unsignedSmallInteger('year');
            $t->unsignedTinyInteger('month');
            T::money($t, 'amount');
        });
        T::create('warehouses', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            $t->string('name');
        });
        T::create('inventory_items', function (Blueprint $t) {
            $t->string('sku', 40);
            $t->string('name');
            $t->string('category')->default('general');
            $t->string('unit', 20)->default('unit');
            $t->decimal('reorder_level', 14, 3)->default(0);
            $t->decimal('average_cost', 19, 6)->default(0);
            $t->boolean('is_active')->default(true);
            $t->unique(['tenant_id', 'sku']);
        });
        T::create('stock_levels', function (Blueprint $t) {
            T::ref($t, 'inventory_item_id', 'inventory_items');
            T::ref($t, 'warehouse_id', 'warehouses');
            $t->decimal('quantity', 14, 3)->default(0);
            $t->unique(['inventory_item_id', 'warehouse_id']);
        });
        T::create('stock_moves', function (Blueprint $t) {
            T::ref($t, 'inventory_item_id', 'inventory_items');
            T::ref($t, 'warehouse_id', 'warehouses');
            $t->decimal('quantity', 14, 3);
            $t->decimal('unit_cost', 19, 6)->default(0);
            $t->string('kind'); // receipt, issue, transfer, adjustment, count, sale
            $t->string('department')->nullable();
            $t->string('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('dedupe_key', 120)->nullable();
            $t->unique(['tenant_id', 'dedupe_key']);
        });
        T::create('purchase_orders', function (Blueprint $t) {
            T::ref($t, 'supplier_id', 'suppliers');
            T::ref($t, 'warehouse_id', 'warehouses');
            $t->string('number', 20);
            $t->string('status')->default('requested'); // requested, approved, partial, received, rejected
            $t->char('currency', 3);
            T::money($t, 'total');
            $t->string('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->unique(['tenant_id', 'number']);
        });
        T::create('purchase_order_lines', function (Blueprint $t) {
            T::ref($t, 'purchase_order_id', 'purchase_orders');
            T::ref($t, 'inventory_item_id', 'inventory_items');
            $t->decimal('quantity', 14, 3);
            $t->decimal('received', 14, 3)->default(0);
            $t->decimal('unit_cost', 19, 6);
        });
        T::create('supplier_invoices', function (Blueprint $t) {
            T::ref($t, 'supplier_id', 'suppliers');
            T::ref($t, 'purchase_order_id', 'purchase_orders', true);
            $t->string('number', 60);
            $t->date('invoice_date');
            $t->date('due_on');
            $t->char('currency', 3);
            $t->decimal('rate_to_base', 20, 10)->default(1);
            T::money($t, 'net', 'tax', 'total', 'paid');
            $t->string('status')->default('unpaid');
            $t->unique(['tenant_id', 'supplier_id', 'number']);
        });
        T::create('outlets', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'warehouse_id', 'warehouses', true);
            $t->string('name');
            $t->string('kind')->default('restaurant');
            $t->decimal('service_charge_percent', 5, 2)->default(0);
            T::money($t, 'room_delivery_fee');
            $t->boolean('guest_ordering')->default(true);
            $t->boolean('is_active')->default(true);
        });
        T::create('menu_items', function (Blueprint $t) {
            T::ref($t, 'outlet_id', 'outlets');
            $t->string('category')->default('Mains');
            $t->string('name');
            $t->string('description')->nullable();
            T::money($t, 'price');
            $t->string('station')->default('kitchen');
            $t->string('modifiers')->nullable(); // "Extra cheese=1000, No onions=0"
            $t->boolean('is_available')->default(true);
        });
        T::create('menu_ingredients', function (Blueprint $t) {
            T::ref($t, 'menu_item_id', 'menu_items');
            T::ref($t, 'inventory_item_id', 'inventory_items');
            $t->decimal('quantity', 14, 4);
        });
        T::create('cashier_shifts', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            $t->foreignId('user_id')->constrained();
            $t->dateTime('opened_at');
            $t->dateTime('closed_at')->nullable();
            T::money($t, 'opening_float', 'expected_cash', 'counted_cash', 'variance');
        });
        T::create('pos_orders', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'outlet_id', 'outlets');
            T::ref($t, 'stay_id', 'stays', true);
            T::ref($t, 'guest_session_id', 'guest_sessions', true);
            T::ref($t, 'payment_id', 'payments', true);
            $t->string('number', 20);
            $t->string('type')->default('dine_in');
            $t->string('table_name', 30)->nullable();
            $t->string('status')->default('sent'); // sent, preparing, ready, served, cancelled
            $t->string('settlement')->default('open'); // open, paid, room
            $t->char('currency', 3);
            T::money($t, 'subtotal', 'discount', 'service_charge', 'net', 'tax', 'tip', 'total');
            $t->json('taxes')->nullable();
            $t->string('note')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('idempotency_key', 80)->nullable();
            $t->unique(['tenant_id', 'number']);
            $t->unique(['tenant_id', 'idempotency_key']);
        });
        T::create('pos_order_items', function (Blueprint $t) {
            T::ref($t, 'pos_order_id', 'pos_orders');
            T::ref($t, 'menu_item_id', 'menu_items');
            $t->string('name');
            $t->unsignedSmallInteger('quantity');
            T::money($t, 'unit_price');
            $t->string('modifiers')->nullable();
            $t->string('note')->nullable();
            $t->string('station')->default('kitchen');
        });
        T::create('employees', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties', true);
            T::ref($t, 'department_id', 'departments', true);
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('code', 20);
            $t->string('first_name');
            $t->string('last_name');
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('position')->nullable();
            $t->string('contract_type')->default('permanent');
            $t->text('national_id')->nullable();
            $t->string('social_security_number')->nullable();
            $t->string('bank_name')->nullable();
            $t->text('bank_account_number')->nullable();
            $t->string('pay_type')->default('monthly'); // monthly, hourly, daily
            T::money($t, 'basic_salary', 'housing_allowance', 'transport_allowance', 'other_allowance');
            $t->date('hired_on');
            $t->date('ended_on')->nullable();
            $t->string('status')->default('active');
            $t->unique(['tenant_id', 'code']);
        });
        T::create('shifts', function (Blueprint $t) {
            T::ref($t, 'employee_id', 'employees');
            $t->date('work_date');
            $t->time('starts_at');
            $t->time('ends_at');
            $t->string('note')->nullable();
        });
        T::create('attendances', function (Blueprint $t) {
            T::ref($t, 'employee_id', 'employees');
            $t->date('work_date');
            $t->string('status')->default('present');
            $t->decimal('hours', 5, 2)->default(8);
            $t->decimal('overtime_hours', 5, 2)->default(0);
            $t->unique(['tenant_id', 'employee_id', 'work_date']);
        });
        T::create('leave_requests', function (Blueprint $t) {
            T::ref($t, 'employee_id', 'employees');
            $t->string('type')->default('annual');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('reason')->nullable();
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('decided_by')->nullable();
        });
        T::create('payroll_adjustments', function (Blueprint $t) {
            T::ref($t, 'employee_id', 'employees');
            $t->char('period', 7);
            $t->string('kind'); // allowance, deduction
            $t->string('description');
            T::money($t, 'amount');
        });
        T::create('payroll_runs', function (Blueprint $t) {
            $t->char('period', 7);
            $t->char('country', 2);
            $t->char('currency', 3);
            $t->string('status')->default('draft'); // draft, approved, paid
            $t->json('rules');
            T::money($t, 'gross', 'employee_deductions', 'employer_contributions', 'net');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->unique(['tenant_id', 'period']);
        });
        T::create('payslips', function (Blueprint $t) {
            T::ref($t, 'payroll_run_id', 'payroll_runs');
            T::ref($t, 'employee_id', 'employees');
            T::money($t, 'gross', 'taxable', 'net', 'employer_total');
            $t->json('breakdown');
            $t->unique(['payroll_run_id', 'employee_id']);
        });
        T::create('message_templates', function (Blueprint $t) {
            $t->string('name');
            $t->string('locale', 5)->default('en');
            $t->string('subject')->nullable();
            $t->text('body');
        });
        T::create('automations', function (Blueprint $t) {
            T::ref($t, 'message_template_id', 'message_templates');
            $t->string('name');
            $t->string('event');
            $t->string('channel')->default('email');
            $t->unsignedInteger('delay_minutes')->default(0);
            $t->boolean('is_marketing')->default(false);
            $t->string('source_condition')->nullable();
            $t->boolean('is_active')->default(true);
        });
        T::create('message_logs', function (Blueprint $t) {
            T::ref($t, 'guest_id', 'guests', true);
            T::ref($t, 'reservation_id', 'reservations', true);
            T::ref($t, 'automation_id', 'automations', true);
            $t->string('channel');
            $t->string('recipient');
            $t->string('subject')->nullable();
            $t->text('body');
            $t->string('status')->default('queued'); // queued, sent, failed, skipped
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('provider_ref')->nullable();
            $t->text('error')->nullable();
            $t->dateTime('send_at');
            $t->dateTime('sent_at')->nullable();
            $t->string('dedupe_key', 120)->nullable();
            $t->unique(['tenant_id', 'dedupe_key']);
            $t->index(['status', 'send_at']);
        });
        T::create('integrations', function (Blueprint $t) {
            $t->string('category');
            $t->string('provider');
            $t->text('credentials')->nullable();
            $t->boolean('is_active')->default(false);
            $t->string('status')->default('untested');
            $t->dateTime('tested_at')->nullable();
            $t->text('last_error')->nullable();
            $t->unique(['tenant_id', 'provider']);
        });
        T::create('integration_logs', function (Blueprint $t) {
            $t->string('provider');
            $t->string('action');
            $t->boolean('ok');
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->text('summary')->nullable();
        });
        T::create('export_jobs', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->string('report');
            $t->string('format', 5);
            $t->json('params')->nullable();
            $t->string('status')->default('queued');
            $t->string('path')->nullable();
            $t->text('error')->nullable();
        });

        // Posted accounting records and the audit trail cannot be edited or removed, even by direct SQL.
        foreach (['journal_entries', 'journal_lines', 'audit_logs'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $op) {
                DB::unprepared("CREATE TRIGGER {$table}_no_".strtolower($op)." BEFORE $op ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$table is append-only'");
            }
        }
    }

    public function down(): void {}
};
