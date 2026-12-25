<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

trait SecuresLogin
{
    public function isLocked(): bool { return $this->locked_until && $this->locked_until->isFuture(); }

    public function recordFailedLogin(): void
    {
        // After a lock has run out the person gets three more tries, not one.
        $n = ($this->locked_until ? min(2, $this->failed_logins) : $this->failed_logins) + 1;
        $this->forceFill(['failed_logins' => $n, 'locked_until' => $n >= 5 ? now()->addMinutes(min(60, 5 * ($n - 4))) : null])->save();
    }

    public function recordLogin(?string $ip): bool
    {
        $newPlace = $this->last_login_ip && $this->last_login_ip !== $ip;
        $this->forceFill(['failed_logins' => 0, 'locked_until' => null, 'last_login_at' => now(), 'last_login_ip' => $ip])->save();
        return $newPlace;
    }

    public function hasTwoFactor(): bool { return $this->two_factor_confirmed_at !== null; }

    /** Accepts each authenticator code once, or a single-use recovery code. */
    public function verifyTwoFactor(string $code): bool
    {
        $code = trim($code);
        if (preg_match('/^\d{6}$/', $code)) {
            $step = (new Google2FA)->verifyKeyNewer($this->two_factor_secret, $code, $this->two_factor_last_step ?? 0, 1);
            if ($step === false) return false;
            $this->forceFill(['two_factor_last_step' => $step])->save();
            return true;
        }
        foreach ($this->two_factor_recovery ?? [] as $i => $hash) {
            if (Hash::check($code, $hash)) {
                $left = $this->two_factor_recovery;
                unset($left[$i]);
                $this->forceFill(['two_factor_recovery' => array_values($left)])->save();
                return true;
            }
        }
        return false;
    }

    public function newRecoveryCodes(): array
    {
        $codes = array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, 8));
        $this->forceFill(['two_factor_recovery' => array_map(fn ($c) => Hash::make($c), $codes)])->save();
        return $codes;
    }
}
