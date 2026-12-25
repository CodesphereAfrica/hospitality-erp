<?php

use App\Support\TenantSchema as T;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $t) {
            $t->char('code', 3)->primary();
            $t->string('name');
            $t->string('symbol', 8);
            $t->unsignedTinyInteger('decimals')->default(2);
            $t->boolean('is_active')->default(true);
        });
        Schema::create('plans', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->string('name');
            $t->string('description')->nullable();
            $t->json('prices');      // {"USD":{"monthly":"29.00","annual":"290.00"}}
            $t->json('limits');      // {"properties":1,"rooms":20,"users":5,...}; null = unlimited
            $t->json('features');
            $t->unsignedSmallInteger('trial_days')->default(14);
            $t->unsignedSmallInteger('grace_days')->default(7);
            $t->boolean('is_public')->default(true);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('tenants', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('trading_name')->nullable();
            $t->string('slug')->unique();
            $t->char('country', 2);
            $t->char('currency', 3);
            $t->string('timezone')->default('UTC');
            $t->string('locale', 5)->default('en');
            $t->string('registration_number')->nullable();
            $t->string('tax_id')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('whatsapp')->nullable();
            $t->string('website')->nullable();
            $t->string('address')->nullable();
            $t->string('city')->nullable();
            $t->string('region')->nullable();
            $t->string('logo_path')->nullable();
            $t->string('brand_color', 9)->default('#0f5c4d');
            $t->text('description')->nullable();
            $t->json('settings')->nullable();
            $t->boolean('is_blocked')->default(false);
            $t->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->unique()->constrained();
            $t->foreignId('plan_id')->constrained();
            $t->foreignId('next_plan_id')->nullable()->constrained('plans');
            $t->string('status')->index(); // pending, trial, active, past_due, suspended, cancelled, expired
            $t->string('interval')->default('monthly');
            $t->char('currency', 3);
            $t->dateTime('trial_ends_at')->nullable();
            $t->dateTime('period_start')->nullable();
            $t->dateTime('period_end')->nullable();
            $t->dateTime('grace_ends_at')->nullable();
            $t->boolean('cancel_at_period_end')->default(false);
            $t->foreignId('promo_id')->nullable();
            $t->json('overrides')->nullable();
            $t->timestamps();
        });
        Schema::create('saas_promos', function (Blueprint $t) {
            $t->id();
            $t->string('code')->unique();
            $t->decimal('percent', 5, 2);
            $t->unsignedInteger('max_uses')->nullable();
            $t->unsignedInteger('uses')->default(0);
            $t->date('expires_on')->nullable();
            $t->timestamps();
        });
        Schema::create('subscription_invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->foreignId('subscription_id')->constrained();
            $t->foreignId('plan_id')->constrained();
            $t->string('number')->unique();
            $t->string('interval');
            $t->char('currency', 3);
            $t->decimal('amount', 19, 4);
            $t->string('status')->index(); // open, paid, void
            $t->date('due_on');
            $t->dateTime('period_start');
            $t->dateTime('period_end');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('next_attempt_at')->nullable();
            $t->dateTime('paid_at')->nullable();
            $t->timestamps();
            $t->unique(['subscription_id', 'period_start']);
        });
        Schema::create('subscription_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('tenant_id')->constrained();
            $t->foreignId('subscription_invoice_id')->constrained();
            $t->string('provider');
            $t->string('reference')->unique();
            $t->string('provider_ref')->nullable();
            $t->char('currency', 3);
            $t->decimal('amount', 19, 4);
            $t->string('status'); // pending, succeeded, failed
            $t->text('error')->nullable();
            $t->timestamps();
        });
        Schema::create('announcements', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->text('body');
            $t->string('kind')->default('announcement');
            $t->dateTime('starts_at')->nullable();
            $t->dateTime('ends_at')->nullable();
            $t->timestamps();
        });
        Schema::create('statutory_rules', function (Blueprint $t) {
            $t->id();
            $t->char('country', 2);
            $t->date('effective_from');
            $t->string('label');
            $t->json('config');
            $t->string('source')->nullable();
            $t->timestamps();
            $t->unique(['country', 'effective_from']);
        });
        Schema::create('platform_settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->text('value')->nullable();
        });
        Schema::create('backup_runs', function (Blueprint $t) {
            $t->id();
            $t->string('path');
            $t->unsignedBigInteger('bytes')->default(0);
            $t->string('sha256', 64)->nullable();
            $t->string('status');
            $t->text('error')->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->nullable()->index();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('platform_admin_id')->nullable();
            $t->string('action')->index();
            $t->string('subject_type')->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->longText('changes')->nullable();
            $t->text('note')->nullable();
            $t->string('ip', 45)->nullable();
            $t->dateTime('created_at');
            $t->char('prev_hash', 64);
            $t->char('hash', 64);
            $t->index(['subject_type', 'subject_id']);
        });
        Schema::create('audit_heads', function (Blueprint $t) {
            $t->unsignedBigInteger('chain')->primary();
            $t->char('hash', 64);
        });
        Schema::create('number_sequences', function (Blueprint $t) {
            $t->foreignId('tenant_id')->constrained();
            $t->string('key');
            $t->unsignedBigInteger('next')->default(1);
            $t->primary(['tenant_id', 'key']);
        });

        T::create('roles', function (Blueprint $t) {
            $t->string('name');
            $t->json('permissions');
            $t->boolean('is_system')->default(false);
            $t->unique(['tenant_id', 'name']);
        });
        T::create('memberships', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            T::ref($t, 'role_id', 'roles');
            $t->json('property_ids')->nullable();
            $t->boolean('is_active')->default(true);
            $t->unique(['tenant_id', 'user_id']);
        });
        T::create('invitations', function (Blueprint $t) {
            $t->string('email');
            T::ref($t, 'role_id', 'roles');
            $t->json('property_ids')->nullable();
            $t->char('token_hash', 64)->unique();
            $t->dateTime('expires_at');
            $t->dateTime('accepted_at')->nullable();
            $t->unsignedBigInteger('invited_by')->nullable();
        });
        T::create('support_tickets', function (Blueprint $t) {
            $t->string('number');
            $t->foreignId('user_id')->constrained();
            $t->string('subject');
            $t->string('priority')->default('normal');
            $t->string('status')->default('open');
            $t->dateTime('first_response_at')->nullable();
            $t->unique(['tenant_id', 'number']);
        });
        T::create('ticket_messages', function (Blueprint $t) {
            T::ref($t, 'support_ticket_id', 'support_tickets');
            $t->string('author_type');
            $t->unsignedBigInteger('author_id');
            $t->string('author_name');
            $t->text('body');
            $t->string('attachment_path')->nullable();
        });
    }

    public function down(): void {}
};
