<?php

use App\Support\TenantSchema as T;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        T::create('reservations', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'guest_id', 'guests');
            T::ref($t, 'company_id', 'companies', true);
            T::ref($t, 'rate_plan_id', 'rate_plans', true);
            $t->string('reference', 20);
            $t->char('public_token', 40)->unique();
            $t->string('status'); // hold, tentative, confirmed, waitlist, checked_in, checked_out, cancelled, no_show, expired
            $t->string('source')->default('direct');
            $t->string('group_name')->nullable();
            $t->date('arrival');
            $t->date('departure');
            $t->unsignedSmallInteger('adults')->default(1);
            $t->unsignedSmallInteger('children')->default(0);
            $t->char('currency', 3);
            T::money($t, 'net', 'tax', 'total', 'deposit_required');
            $t->string('promo_code', 30)->nullable();
            $t->dateTime('hold_expires_at')->nullable();
            $t->text('special_requests')->nullable();
            $t->json('policy')->nullable();
            $t->string('cancel_reason')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->string('idempotency_key', 80)->nullable();
            $t->unique(['tenant_id', 'reference']);
            $t->unique(['tenant_id', 'idempotency_key']);
            $t->index(['tenant_id', 'property_id', 'status', 'arrival'], 'res_arrival');
            $t->index(['status', 'hold_expires_at']);
        });
        T::create('reservation_rooms', function (Blueprint $t) {
            T::ref($t, 'reservation_id', 'reservations');
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'room_type_id', 'room_types');
            T::ref($t, 'room_id', 'rooms', true);
            $t->date('arrival');
            $t->date('departure');
            $t->unsignedSmallInteger('adults')->default(1);
            $t->unsignedSmallInteger('children')->default(0);
            $t->string('status')->default('booked'); // booked, in_house, departed, released, waitlist
            $t->json('nightly'); // {"2026-12-24":"100.00"}
            $t->index(['tenant_id', 'room_type_id', 'status', 'arrival', 'departure'], 'rr_demand');
        });
        T::create('folios', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'reservation_id', 'reservations');
            T::ref($t, 'guest_id', 'guests');
            T::ref($t, 'company_id', 'companies', true);
            $t->string('number', 20);
            $t->char('currency', 3);
            $t->string('status')->default('open'); // open, closed, city_ledger
            $t->unique(['tenant_id', 'number']);
        });
        T::create('stays', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'reservation_id', 'reservations');
            T::ref($t, 'reservation_room_id', 'reservation_rooms');
            T::ref($t, 'room_id', 'rooms');
            T::ref($t, 'guest_id', 'guests');
            T::ref($t, 'folio_id', 'folios');
            $t->string('status')->default('active'); // active, closed
            $t->text('pin')->nullable();
            $t->dateTime('checked_in_at');
            $t->dateTime('expires_at');
            $t->dateTime('checked_out_at')->nullable();
            $t->unique('reservation_room_id');
        });
        T::create('folio_lines', function (Blueprint $t) {
            T::ref($t, 'folio_id', 'folios');
            $t->string('kind'); // accommodation, fnb, laundry, service, fee, adjustment
            $t->string('description');
            $t->decimal('quantity', 12, 3)->default(1);
            T::money($t, 'net', 'tax', 'gross');
            $t->json('taxes')->nullable();
            $t->date('service_date');
            $t->string('dedupe_key', 100)->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique();
            $t->unsignedBigInteger('invoice_id')->nullable()->index();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unique(['tenant_id', 'dedupe_key']);
        });
        T::create('payments', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties', true);
            T::ref($t, 'folio_id', 'folios', true);
            T::ref($t, 'refund_of_id', 'payments', true);
            $t->string('number', 20);
            $t->string('kind')->default('payment'); // payment, deposit, refund
            $t->string('method'); // cash, card, bank, mobile, loyalty
            $t->string('provider')->nullable();
            $t->char('currency', 3);
            T::money($t, 'amount', 'base_amount', 'folio_amount');
            $t->decimal('rate_to_base', 20, 10)->default(1);
            $t->string('rate_source')->nullable();
            $t->string('external_ref')->nullable();
            $t->unsignedBigInteger('account_id')->nullable();
            $t->unsignedBigInteger('cashier_shift_id')->nullable();
            $t->string('note')->nullable();
            $t->unsignedBigInteger('received_by')->nullable();
            $t->dateTime('received_at');
            $t->string('idempotency_key', 120)->nullable();
            $t->unique(['tenant_id', 'number']);
            $t->unique(['tenant_id', 'idempotency_key']);
        });
        T::create('payment_intents', function (Blueprint $t) {
            T::ref($t, 'reservation_id', 'reservations', true);
            T::ref($t, 'folio_id', 'folios', true);
            T::ref($t, 'payment_id', 'payments', true);
            $t->string('provider');
            $t->char('reference', 36)->unique();
            $t->string('provider_ref')->nullable()->index();
            $t->char('currency', 3);
            T::money($t, 'amount');
            $t->string('payer')->nullable();
            $t->string('status')->default('pending'); // pending, succeeded, failed, review
            $t->text('error')->nullable();
            $t->string('checkout_url', 1000)->nullable();
        });
        T::create('webhook_events', function (Blueprint $t) {
            $t->string('provider');
            $t->string('event_id');
            $t->json('payload');
            $t->string('status')->default('received');
            $t->text('error')->nullable();
            $t->unique(['tenant_id', 'provider', 'event_id']);
        });
        T::create('refund_requests', function (Blueprint $t) {
            T::ref($t, 'payment_id', 'payments');
            T::money($t, 'amount');
            $t->string('reason');
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('requested_by');
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->unsignedBigInteger('refund_payment_id')->nullable();
        });
        T::create('invoices', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'folio_id', 'folios', true);
            T::ref($t, 'original_invoice_id', 'invoices', true);
            $t->string('number', 30);
            $t->string('type')->default('invoice'); // proforma, invoice, credit_note
            $t->string('customer_name');
            $t->string('customer_tax_id')->nullable();
            $t->string('customer_address')->nullable();
            $t->char('currency', 3);
            $t->decimal('rate_to_base', 20, 10)->default(1);
            T::money($t, 'net', 'tax', 'total', 'base_total');
            $t->json('lines');
            $t->json('taxes')->nullable();
            $t->string('reason')->nullable();
            $t->string('fiscal_status')->default('not_required'); // not_required, pending, accepted, failed
            $t->dateTime('issued_at');
            $t->unsignedBigInteger('issued_by')->nullable();
            $t->unique(['tenant_id', 'number']);
        });
        T::create('fiscal_documents', function (Blueprint $t) {
            T::ref($t, 'invoice_id', 'invoices');
            $t->string('adapter');
            $t->unsignedBigInteger('sequence');
            $t->string('status')->default('pending'); // pending, sending, accepted, failed, unknown
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->longText('request')->nullable();
            $t->longText('response')->nullable();
            $t->string('receipt_number')->nullable();
            $t->string('sdc_id')->nullable();
            $t->string('signature')->nullable();
            $t->string('internal_data')->nullable();
            $t->text('error')->nullable();
            $t->dateTime('next_attempt_at')->nullable();
            $t->dateTime('accepted_at')->nullable();
            $t->unique(['tenant_id', 'invoice_id']);
            $t->unique(['tenant_id', 'adapter', 'sequence']);
        });
        T::create('departments', function (Blueprint $t) {
            $t->string('name');
            $t->unique(['tenant_id', 'name']);
        });
        T::create('guest_sessions', function (Blueprint $t) {
            T::ref($t, 'stay_id', 'stays');
            $t->string('name');
            $t->char('token_hash', 64)->unique();
            $t->dateTime('last_seen_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
        });
        T::create('service_requests', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'room_id', 'rooms');
            T::ref($t, 'stay_id', 'stays', true);
            T::ref($t, 'guest_session_id', 'guest_sessions', true);
            $t->string('reference', 20);
            $t->string('category');
            $t->string('department');
            $t->text('details')->nullable();
            $t->string('status')->default('new'); // new, assigned, in_progress, completed, cancelled
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->string('staff_note')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->unique(['tenant_id', 'reference']);
        });
        T::create('housekeeping_tasks', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'room_id', 'rooms');
            $t->string('kind')->default('departure');
            $t->string('status')->default('pending'); // pending, in_progress, inspection, approved, cancelled
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->json('checklist')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->unsignedBigInteger('inspected_by')->nullable();
            $t->dateTime('inspected_at')->nullable();
            $t->string('note')->nullable();
        });
        T::create('lost_items', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'room_id', 'rooms', true);
            $t->string('description');
            $t->date('found_on');
            $t->string('storage_location')->nullable();
            $t->string('status')->default('stored');
            $t->string('claimed_by')->nullable();
        });
        T::create('suppliers', function (Blueprint $t) {
            $t->string('name');
            $t->string('tax_id')->nullable();
            $t->string('contact_name')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('address')->nullable();
            $t->unsignedSmallInteger('payment_terms')->default(30);
            $t->boolean('is_active')->default(true);
        });
        T::create('assets', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'room_id', 'rooms', true);
            T::ref($t, 'supplier_id', 'suppliers', true);
            $t->string('name');
            $t->string('category')->nullable();
            $t->string('serial_number')->nullable();
            $t->string('location')->nullable();
            $t->date('purchased_on')->nullable();
            T::money($t, 'cost', 'salvage_value', 'accumulated_depreciation');
            $t->unsignedSmallInteger('useful_life_months')->nullable();
            $t->date('warranty_until')->nullable();
            $t->unsignedSmallInteger('service_interval_days')->nullable();
            $t->date('next_service_on')->nullable();
            $t->date('depreciated_to')->nullable();
            $t->boolean('is_active')->default(true);
        });
        T::create('maintenance_requests', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'room_id', 'rooms', true);
            T::ref($t, 'asset_id', 'assets', true);
            $t->string('number', 20);
            $t->string('title');
            $t->text('description')->nullable();
            $t->string('severity')->default('normal'); // low, normal, high, critical
            $t->string('kind')->default('corrective');
            $t->string('status')->default('open'); // open, in_progress, resolved, approved
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedBigInteger('reported_by')->nullable();
            $t->unsignedSmallInteger('expected_days')->default(1);
            T::money($t, 'cost');
            $t->text('resolution')->nullable();
            $t->dateTime('resolved_at')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
            $t->unique(['tenant_id', 'number']);
        });
        T::create('feedback', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'guest_id', 'guests', true);
            T::ref($t, 'stay_id', 'stays', true);
            $t->string('kind')->default('feedback');
            $t->unsignedTinyInteger('rating')->nullable();
            $t->text('comments')->nullable();
            $t->string('status')->default('open');
            $t->text('response')->nullable();
        });
    }

    public function down(): void {}
};
