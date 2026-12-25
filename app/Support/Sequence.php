<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Gap-free document numbers: call inside the transaction that creates the document. */
class Sequence
{
    public static function next(string $key, string $prefix, int $pad = 6): string
    {
        return DB::transaction(function () use ($key, $prefix, $pad) {
            $tenant = Tenancy::current()->id();
            DB::table('number_sequences')->insertOrIgnore(['tenant_id' => $tenant, 'key' => $key, 'next' => 1]);
            $n = DB::table('number_sequences')->where(['tenant_id' => $tenant, 'key' => $key])->lockForUpdate()->value('next');
            DB::table('number_sequences')->where(['tenant_id' => $tenant, 'key' => $key])->update(['next' => $n + 1]);
            return $prefix.str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
        });
    }

    public static function prefix(string $key, string $default): string
    {
        return Tenancy::current()->tenant()->setting("prefix_$key", $default);
    }
}
