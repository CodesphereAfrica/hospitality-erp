<?php

namespace App\Models;

use App\Models\Concerns\SecuresLogin;
use Illuminate\Foundation\Auth\User as Authenticatable;

class PlatformAdmin extends Authenticatable
{
    use SecuresLogin;

    protected $fillable = ['name', 'email', 'password', 'is_active'];
    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'two_factor_secret' => 'encrypted', 'two_factor_recovery' => 'encrypted:array', 'two_factor_confirmed_at' => 'datetime', 'locked_until' => 'datetime', 'last_login_at' => 'datetime'];
    }
}
