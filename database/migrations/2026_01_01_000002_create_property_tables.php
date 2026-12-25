<?php

use App\Support\TenantSchema as T;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        T::create('properties', function (Blueprint $t) {
            $t->string('name');
            $t->string('code', 10);
            $t->string('slug');
            $t->string('type')->default('hotel');
            $t->string('phone')->nullable();
            $t->string('email')->nullable();
            $t->string('address')->nullable();
            $t->string('city')->nullable();
            $t->char('country', 2)->nullable();
            $t->string('timezone')->default('UTC');
            $t->char('currency', 3);
            $t->time('check_in_time')->default('14:00');
            $t->time('check_out_time')->default('11:00');
            $t->unsignedSmallInteger('grace_minutes')->default(60);
            $t->decimal('late_checkout_fee', 19, 4)->default(0);
            $t->decimal('early_checkin_fee', 19, 4)->default(0);
            $t->unsignedSmallInteger('hold_minutes')->default(30);
            $t->boolean('inspection_required')->default(true);
            $t->boolean('website_enabled')->default(false);
            $t->text('description')->nullable();
            $t->text('policies')->nullable();
            $t->string('wifi_name')->nullable();
            $t->string('wifi_password')->nullable();
            $t->string('emergency_contacts', 1000)->nullable();
            $t->text('local_info')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unique(['tenant_id', 'code']);
            $t->unique(['tenant_id', 'slug']);
        });
        T::create('buildings', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            $t->string('name');
            $t->unsignedSmallInteger('floors')->default(1);
        });
        T::create('room_types', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            $t->string('name');
            $t->string('code', 12);
            $t->string('category')->default('double');
            $t->text('description')->nullable();
            T::money($t, 'base_rate', 'extra_bed_rate');
            $t->unsignedTinyInteger('max_adults')->default(2);
            $t->unsignedTinyInteger('max_children')->default(1);
            $t->unsignedTinyInteger('max_occupancy')->default(3);
            $t->unsignedTinyInteger('extra_beds')->default(0);
            $t->text('amenities')->nullable();
            $t->string('photo_path')->nullable();
            $t->boolean('is_public')->default(true);
            $t->boolean('is_active')->default(true);
            $t->unique(['tenant_id', 'property_id', 'code']);
        });
        T::create('rooms', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'building_id', 'buildings', true);
            T::ref($t, 'room_type_id', 'room_types');
            $t->string('number', 20);
            $t->string('floor', 10)->nullable();
            $t->string('status')->default('ready'); // ready, occupied, checkout, dirty, cleaning, inspection, maintenance
            $t->boolean('is_accessible')->default(false);
            $t->boolean('is_active')->default(true);
            $t->string('connecting_room', 20)->nullable();
            $t->string('notes')->nullable();
            $t->char('qr_token', 40)->unique();
            $t->unique(['tenant_id', 'property_id', 'number']);
        });
        // One row per room per night taken. The unique key makes a double booking impossible at database level.
        T::create('room_nights', function (Blueprint $t) {
            T::ref($t, 'room_id', 'rooms');
            $t->date('night');
            $t->string('source', 12); // stay | block
            $t->unsignedBigInteger('source_id');
            $t->unique(['room_id', 'night']);
            $t->index(['source', 'source_id']);
        });
        T::create('room_blocks', function (Blueprint $t) {
            T::ref($t, 'room_id', 'rooms');
            $t->date('starts_on');
            $t->date('ends_on'); // exclusive
            $t->string('reason');
            $t->unsignedBigInteger('maintenance_request_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->dateTime('released_at')->nullable();
        });
        T::create('taxes', function (Blueprint $t) {
            $t->string('name');
            $t->string('code', 20);
            $t->decimal('rate', 7, 4);
            $t->string('applies_to')->default('all'); // all, accommodation, sales
            $t->string('fiscal_code', 5)->nullable();
            $t->date('effective_from')->nullable();
            $t->date('effective_to')->nullable();
            $t->boolean('is_active')->default(true);
        });
        T::create('companies', function (Blueprint $t) {
            $t->string('name');
            $t->string('kind')->default('corporate');
            $t->string('tax_id')->nullable();
            $t->string('contact_name')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('address')->nullable();
            T::money($t, 'credit_limit');
            $t->unsignedSmallInteger('payment_terms')->default(30);
            $t->decimal('commission_percent', 5, 2)->default(0);
            $t->boolean('is_active')->default(true);
        });
        T::create('rate_plans', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'company_id', 'companies', true);
            $t->string('name');
            $t->string('code', 20);
            $t->string('meal_plan')->default('room_only');
            $t->string('adjust_type')->default('percent');
            $t->decimal('adjust_value', 19, 4)->default(0);
            $t->unsignedSmallInteger('min_stay')->default(1);
            $t->unsignedSmallInteger('max_stay')->nullable();
            $t->unsignedSmallInteger('min_advance_days')->default(0);
            $t->unsignedSmallInteger('max_advance_days')->nullable();
            $t->boolean('is_refundable')->default(true);
            $t->unsignedSmallInteger('free_cancel_hours')->default(48);
            $t->decimal('cancel_fee_percent', 5, 2)->default(0);
            $t->decimal('deposit_percent', 5, 2)->default(0);
            $t->boolean('is_public')->default(true);
            $t->boolean('is_active')->default(true);
            $t->unique(['tenant_id', 'property_id', 'code']);
        });
        T::create('rate_rules', function (Blueprint $t) {
            T::ref($t, 'property_id', 'properties');
            T::ref($t, 'room_type_id', 'room_types', true);
            $t->string('name');
            $t->string('season')->default('custom');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->json('weekdays')->nullable();
            $t->decimal('min_occupancy', 5, 2)->nullable();
            $t->unsignedSmallInteger('min_advance_days')->nullable();
            $t->unsignedSmallInteger('max_advance_days')->nullable();
            $t->string('adjust_type')->default('percent');
            $t->decimal('adjust_value', 19, 4);
            $t->unsignedSmallInteger('priority')->default(10);
            $t->unsignedSmallInteger('min_stay')->nullable();
            $t->string('status')->default('pending'); // pending, approved, rejected
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('approved_by')->nullable();
        });
        T::create('promo_codes', function (Blueprint $t) {
            $t->string('code', 30);
            $t->decimal('percent', 5, 2);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();
            $t->unsignedInteger('max_uses')->nullable();
            $t->unsignedInteger('uses')->default(0);
            $t->boolean('is_active')->default(true);
            $t->unique(['tenant_id', 'code']);
        });
        T::create('loyalty_tiers', function (Blueprint $t) {
            $t->string('name');
            $t->unsignedInteger('min_points')->default(0);
            $t->decimal('multiplier', 5, 2)->default(1);
            $t->decimal('discount_percent', 5, 2)->default(0);
            $t->string('benefits')->nullable();
        });
        T::create('guests', function (Blueprint $t) {
            $t->string('first_name');
            $t->string('last_name');
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->char('nationality', 2)->nullable();
            $t->string('id_type')->nullable();
            $t->text('id_number')->nullable();
            $t->date('date_of_birth')->nullable();
            $t->string('language', 5)->default('en');
            $t->string('classification')->default('new');
            T::ref($t, 'company_id', 'companies', true);
            $t->text('preferences')->nullable();
            $t->text('notes')->nullable();
            $t->boolean('marketing_consent')->default(false);
            $t->boolean('messaging_opt_out')->default(false);
            $t->integer('loyalty_points')->default(0);
            $t->integer('lifetime_points')->default(0);
            $t->dateTime('anonymized_at')->nullable();
            $t->index(['tenant_id', 'last_name']);
            $t->index(['tenant_id', 'email']);
        });
        T::create('loyalty_transactions', function (Blueprint $t) {
            T::ref($t, 'guest_id', 'guests');
            $t->integer('points');
            $t->string('reason');
            $t->string('dedupe_key')->nullable();
            $t->date('expires_on')->nullable();
            $t->unique(['tenant_id', 'dedupe_key']);
        });
    }

    public function down(): void {}
};
