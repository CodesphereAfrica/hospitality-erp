<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SaasPromo extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array { return ['expires_on' => 'date']; }

    public static function usable(?string $code): ?self
    {
        if (! $code) return null;
        $p = self::where('code', strtoupper(trim($code)))->first();
        return $p && (! $p->expires_on || $p->expires_on->endOfDay()->isFuture()) && ($p->max_uses === null || $p->uses < $p->max_uses) ? $p : null;
    }
}
