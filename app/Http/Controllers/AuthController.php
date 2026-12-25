<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\OnboardingService;
use App\Services\SubscriptionService;
use App\Support\Audit;
use App\Support\Tenancy;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Registered;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as Strong;

class AuthController extends Controller
{
    private function guardName(Request $r): string { return $r->is('platform*') ? 'platform' : 'web'; }

    public function home() { return view('site.landing', ['plans' => Plan::where(['is_public' => true, 'is_active' => true])->orderBy('sort')->get()]); }

    public function login(Request $r) { $p = $this->guardName($r) === 'platform';
        return view('auth.login', ['platform' => $p, 'org' => $p || ! is_string($r->cookie('org')) ? null : \App\Models\Tenant::where(['slug' => $r->cookie('org'), 'is_blocked' => false])->first()]); }

    public function attempt(Request $r)
    {
        $d = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        $g = $this->guardName($r);
        $u = ($g === 'platform' ? PlatformAdmin::where('is_active', true) : User::query())->where('email', strtolower($d['email']))->first();
        try {
            $valid = Hash::check($d['password'], $u->password ?? '$2y$12$ltw5iEHLlEBfVjx6gH5xTepyoxq0GMJ.v5zrxpyYv5xoTXn0fT0o.'); // same work whether or not the account exists
        } catch (\RuntimeException) {
            $valid = false; // the stored password is not a real hash, for example typed straight into the database
        }
        if (! $u || $u->isLocked() || ! $valid) {
            if ($u && ! $u->isLocked()) $u->recordFailedLogin();
            Audit::log('login.failed', $u, [], 'email '.substr(hash('sha256', strtolower($d['email'])), 0, 12));
            return back()->withInput($r->only('email'))->withErrors(['email' => $u?->isLocked() ? 'Too many attempts. Try again in a few minutes.' : 'These details do not match an account.']);
        }
        if ($u->hasTwoFactor()) {
            $r->session()->put("2fa.$g", ['id' => $u->id, 'at' => time(), 'remember' => $r->boolean('remember')]);
            return redirect()->route($g === 'platform' ? 'platform.2fa' : '2fa');
        }
        return $this->enter($r, $g, $u, $r->boolean('remember'));
    }

    private function enter(Request $r, string $g, $u, bool $remember)
    {
        Auth::guard($g)->login($u, $remember && $g === 'web');
        $r->session()->regenerate();
        $new = $u->recordLogin($r->ip());
        Audit::log('login', $u);
        if ($new) try { Mail::html(view('mail.platform', ['subject' => 'New sign-in', 'body' => "Your account was used from a new address ({$r->ip()}). If this was not you, change your password and sign out other devices."])->render(), fn ($m) => $m->to($u->email)->subject('New sign-in to your account')); } catch (\Throwable $e) { report($e); }
        if ($g === 'platform') return redirect()->intended(route('platform.home'));
        return redirect()->intended(route('app.home'));
    }

    public function challenge(Request $r)
    {
        $g = $this->guardName($r);
        return $r->session()->has("2fa.$g") ? view('auth.challenge', ['platform' => $g === 'platform']) : redirect()->route($g === 'platform' ? 'platform.login' : 'login');
    }

    public function answer(Request $r)
    {
        $g = $this->guardName($r);
        $s = $r->session()->get("2fa.$g");
        $r->validate(['code' => 'required|string|max:20']);
        if (! $s || time() - $s['at'] > 600) return redirect()->route($g === 'platform' ? 'platform.login' : 'login')->withErrors(['email' => 'Please sign in again.']);
        $u = $g === 'platform' ? PlatformAdmin::find($s['id']) : User::find($s['id']);
        if (! $u || $u->isLocked() || ! $u->verifyTwoFactor($r->input('code'))) { $u && ! $u->isLocked() && $u->recordFailedLogin(); return back()->withErrors(['code' => 'That code is not valid.']); }
        $r->session()->forget("2fa.$g");
        return $this->enter($r, $g, $u, $s['remember']);
    }

    public function logout(Request $r)
    {
        $g = $this->guardName($r);
        Auth::guard($g)->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();
        return redirect()->route($g === 'platform' ? 'platform.login' : 'login');
    }

    // ---- Organization sign-up ----

    public function register(Request $r)
    {
        return view('auth.register', ['plans' => Plan::where(['is_public' => true, 'is_active' => true])->orderBy('sort')->get(), 'currencies' => Currency::where('is_active', true)->orderBy('code')->get(), 'countries' => self::countries(), 'zones' => timezone_identifiers_list()]);
    }

    public function store(Request $r, OnboardingService $on)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:190|unique:users,email', 'password' => ['required', 'confirmed', Strong::defaults()], 'organization' => 'required|string|max:120', 'property_type' => ['required', Rule::in(array_keys(self::TYPES))], 'country' => ['required', Rule::in(array_keys(self::countries()))], 'currency' => ['required', Rule::exists('currencies', 'code')->where('is_active', true)], 'timezone' => 'required|timezone', 'plan' => ['required', Rule::exists('plans', 'code')->where('is_active', true)->where('is_public', true)], 'interval' => ['required', Rule::in(array_keys(Plan::INTERVALS))], 'promo' => 'nullable|string|max:30', 'terms' => 'accepted']);
        $u = DB::transaction(function () use ($d, $on) {
            $u = User::create(['name' => $d['name'], 'email' => strtolower($d['email']), 'password' => $d['password']]);
            $on->create($u, ['name' => $d['organization'], 'property_type' => $d['property_type'], 'country' => $d['country'], 'currency' => $d['currency'], 'timezone' => $d['timezone'], 'email' => $u->email], Plan::where('code', $d['plan'])->first(), $d['interval'], $d['promo'] ?? null);
            return $u;
        });
        try { event(new Registered($u)); } catch (\Throwable $e) { report($e); }
        Auth::guard('web')->login($u);
        $r->session()->regenerate();
        return redirect()->route('app.home')->with('ok', 'Welcome! Your workspace is ready. Start by adding room types and rooms.');
    }

    // ---- Password and email ----

    public function forgot() { return view('auth.forgot'); }

    public function sendReset(Request $r)
    {
        $r->validate(['email' => 'required|email']);
        try { Password::sendResetLink(['email' => strtolower($r->email)]); } catch (\Throwable $e) { report($e); }
        return back()->with('ok', 'If that address has an account, a reset link is on its way.');
    }

    public function reset(Request $r, string $token) { return view('auth.reset', ['token' => $token, 'email' => $r->email]); }

    public function saveReset(Request $r)
    {
        $d = $r->validate(['token' => 'required', 'email' => 'required|email', 'password' => ['required', 'confirmed', Strong::defaults()]]);
        $st = Password::reset(['email' => strtolower($d['email'])] + $d + ['password_confirmation' => $r->password_confirmation], function (User $u, string $pw) {
            $u->forceFill(['password' => $pw, 'must_change_password' => false, 'remember_token' => Str::random(60), 'failed_logins' => 0, 'locked_until' => null])->save();
            DB::table('sessions')->where('user_id', $u->id)->delete();
            event(new PasswordReset($u));
        });
        return $st === Password::PASSWORD_RESET ? redirect()->route('login')->with('ok', 'Password changed. Please sign in.') : back()->withErrors(['email' => 'This link is invalid or has expired.']);
    }

    public function verify(EmailVerificationRequest $r) { $r->fulfill(); return redirect()->route('app.home')->with('ok', 'Email confirmed.'); }
    public function resend(Request $r) { $r->user()->sendEmailVerificationNotification(); return back()->with('ok', 'Confirmation email sent.'); }

    public function confirm() { return view('auth.confirm'); }

    public function saveConfirm(Request $r)
    {
        if (! Hash::check((string) $r->input('password'), $r->user()->password)) return back()->withErrors(['password' => 'That password is not correct.']);
        $r->session()->passwordConfirmed();
        return redirect()->intended(route('app.home'));
    }

    // ---- Invitations ----

    private function invite(string $token): Invitation
    {
        return Tenancy::current()->unscoped(fn () => Invitation::with(['role' => fn ($q) => $q->withoutGlobalScopes()])->where('token_hash', hash('sha256', $token))->whereNull('accepted_at')->where('expires_at', '>', now())->first()) ?? abort(404, 'This invitation is no longer valid.');
    }

    public function invitation(string $token)
    {
        $i = $this->invite($token);
        return view('auth.invitation', ['invitation' => $i, 'token' => $token, 'exists' => User::where('email', $i->email)->exists(), 'tenant' => \App\Models\Tenant::find($i->tenant_id)]);
    }

    public function accept(Request $r, string $token)
    {
        $i = $this->invite($token);
        $u = User::where('email', $i->email)->first();
        $d = [];
        if ($u) {
            $r->validate(['password' => 'required']);
            if ($u->isLocked() || ! Hash::check($r->password, $u->password)) { $u->isLocked() || $u->recordFailedLogin(); return back()->withErrors(['password' => 'That password is not correct.']); }
        } else {
            $d = $r->validate(['name' => 'required|string|max:120', 'password' => ['required', 'confirmed', Strong::defaults()]]);
        }
        $t = \App\Models\Tenant::findOrFail($i->tenant_id);
        Tenancy::current()->run($t, function () use ($i, &$u, $d) {
            app(SubscriptionService::class)->assertLimit('users');
            DB::transaction(function () use ($i, &$u, $d) {
                $u ??= User::create(['name' => $d['name'], 'email' => $i->email, 'password' => $d['password']]);
                if (! $u->hasVerifiedEmail()) $u->markEmailAsVerified();
                Membership::updateOrCreate(['user_id' => $u->id], ['role_id' => $i->role_id, 'property_ids' => $i->property_ids, 'is_active' => true]);
                $i->update(['accepted_at' => now()]);
            });
        });
        if ($u->hasTwoFactor()) return redirect()->route('login')->with('ok', 'Invitation accepted. Please sign in.');
        Auth::guard('web')->login($u);
        $r->session()->regenerate();
        $r->session()->put('tenant_id', $i->tenant_id);
        return redirect()->route('app.home');
    }

    public const TYPES = ['hotel' => 'Hotel', 'guesthouse' => 'Guest house', 'resort' => 'Resort', 'lodge' => 'Lodge', 'motel' => 'Motel', 'apartment' => 'Serviced apartments', 'hostel' => 'Hostel', 'boutique' => 'Boutique hotel', 'vacation_rental' => 'Vacation rental'];

    public static function countries(): array
    {
        static $c;
        if ($c) return $c;
        foreach (\ResourceBundle::create('en', 'ICUDATA-region')->get('Countries') as $k => $n) if (preg_match('/^[A-Z]{2}$/', $k) && ! in_array($k, ['EU', 'EZ', 'UN', 'ZZ', 'XA', 'XB', 'QO'])) $c[$k] = $n;
        asort($c);
        return $c;
    }
}