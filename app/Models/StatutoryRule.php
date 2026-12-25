<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StatutoryRule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array { return ['config' => 'array', 'effective_from' => 'date:Y-m-d']; }

    public static function for(string $country, string $date): ?self
    {
        return self::where('country', $country)->where('effective_from', '<=', $date)->orderByDesc('effective_from')->first();
    }
}
