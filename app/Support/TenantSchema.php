<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates tenant-owned tables. References between them use composite foreign keys (tenant_id, x_id),
 * so the database itself rejects a row in one tenant that points at a row in another.
 */
class TenantSchema
{
    public static function create(string $table, callable $fn): void
    {
        Schema::create($table, function (Blueprint $t) use ($fn, $table) {
            $t->id();
            $t->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
            $t->unique(['tenant_id', 'id'], "{$table}_tid"); // first, so a table can refer to itself
            $fn($t);
            $t->timestamps();
        });
    }

    public static function ref(Blueprint $t, string $col, string $parent, bool $nullable = false): void
    {
        $c = $t->unsignedBigInteger($col);
        if ($nullable) $c->nullable();
        $t->foreign(['tenant_id', $col], substr($t->getTable(), 0, 30).'_'.substr($col, 0, 24).'_fk')->references(['tenant_id', 'id'])->on($parent)->restrictOnDelete();
    }

    public static function money(Blueprint $t, string ...$cols): void
    {
        foreach ($cols as $c) $t->decimal($c, 19, 4)->default(0);
    }
}
