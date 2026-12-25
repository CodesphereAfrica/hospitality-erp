<?php

namespace App\Models;

use App\Models\Concerns\SecuresLogin;
use App\Support\Tenancy;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, Notifiable, SecuresLogin;

    protected $fillable = ['name', 'email', 'password', 'phone', 'locale', 'theme'];
    protected $hidden = ['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery'];

    protected function casts(): array
    {
        return ['must_change_password' => 'boolean', 'email_verified_at' => 'datetime', 'password' => 'hashed', 'two_factor_secret' => 'encrypted', 'two_factor_recovery' => 'encrypted:array', 'two_factor_confirmed_at' => 'datetime', 'locked_until' => 'datetime', 'last_login_at' => 'datetime'];
    }

    public function memberships() { return $this->hasMany(Membership::class); }

    /** Permission inside the current tenant only. */
    public function allowed(string $permission): bool
    {
        $m = Tenancy::current()->membership();
        if (! $m || (int) $m->user_id !== (int) $this->id || ! $m->is_active) return false;
        $p = $m->role->permissions ?? [];
        return in_array('*', $p, true) || in_array($permission, $p, true);
    }
}
