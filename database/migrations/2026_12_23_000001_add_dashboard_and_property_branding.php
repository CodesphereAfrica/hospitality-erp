<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', fn (Blueprint $t) => $t->json('preferences')->nullable()->after('property_ids'));
        Schema::table('properties', fn (Blueprint $t) => $t->string('logo_path')->nullable()->after('slug'));
        Schema::table('users', fn (Blueprint $t) => $t->boolean('must_change_password')->default(false)->after('password'));
    }

    public function down(): void
    {
        Schema::table('memberships', fn (Blueprint $t) => $t->dropColumn('preferences'));
        Schema::table('properties', fn (Blueprint $t) => $t->dropColumn('logo_path'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('must_change_password'));
    }
};
