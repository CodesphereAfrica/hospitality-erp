<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $auth = function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->text('two_factor_secret')->nullable();
            $t->text('two_factor_recovery')->nullable();
            $t->dateTime('two_factor_confirmed_at')->nullable();
            $t->unsignedBigInteger('two_factor_last_step')->nullable();
            $t->unsignedSmallInteger('failed_logins')->default(0);
            $t->dateTime('locked_until')->nullable();
            $t->dateTime('last_login_at')->nullable();
            $t->string('last_login_ip', 45)->nullable();
            $t->rememberToken();
            $t->timestamps();
        };
        Schema::create('users', function (Blueprint $t) use ($auth) {
            $auth($t);
            $t->dateTime('email_verified_at')->nullable();
            $t->string('phone')->nullable();
            $t->string('locale', 5)->default('en');
            $t->string('theme', 10)->default('light');
        });
        Schema::create('platform_admins', function (Blueprint $t) use ($auth) {
            $auth($t);
            $t->boolean('is_active')->default(true);
        });
        Schema::create('password_reset_tokens', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->dateTime('created_at')->nullable();
        });
        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->foreignId('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        foreach (['users', 'platform_admins', 'password_reset_tokens', 'sessions'] as $t) Schema::dropIfExists($t);
    }
};
