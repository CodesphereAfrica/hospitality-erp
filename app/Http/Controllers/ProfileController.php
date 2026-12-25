<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Support\Audit;
use App\Support\Tenancy;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use PragmaRX\Google2FA\Google2FA;

class ProfileController extends Controller
{
    public static function qr(string $text, int $size = 220): string
    {
        return preg_replace('/^<\?xml[^>]*\?>\s*/', '', (new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd)))->writeString($text));
    }

    public function show(Request $r)
    {
        $u = $r->user();
        $qr = null;
        if (! $u->hasTwoFactor() && $u->two_factor_secret) $qr = self::qr((new Google2FA)->getQRCodeUrl(config('app.name'), $u->email, $u->two_factor_secret));
        $e = Employee::withoutGlobalScopes()->where(['tenant_id' => Tenancy::current()->id(), 'user_id' => $u->id])->first();
        return view('app.profile', ['u' => $u, 'qr' => $qr, 'sessions' => DB::table('sessions')->where('user_id', $u->id)->orderByDesc('last_activity')->get(), 'tokens' => $u->tokens()->latest()->get(), 'employee' => $e,
            'shifts' => $e ? Shift::where('employee_id', $e->id)->where('work_date', '>=', now()->toDateString())->orderBy('work_date')->limit(14)->get() : [], 'leaves' => $e ? LeaveRequest::where('employee_id', $e->id)->latest()->limit(10)->get() : [],
            'slips' => $e ? $e->payslips()->with('payrollRun')->whereHas('payrollRun', fn ($q) => $q->whereIn('status', ['approved', 'paid']))->latest('id')->limit(12)->get() : []]);
    }

    public function update(Request $r)
    {
        $r->user()->update($r->validate(['name' => 'required|string|max:120', 'phone' => 'nullable|string|max:30', 'locale' => ['required', Rule::in(array_keys(config('erp.locales')))], 'theme' => 'required|in:light,dark']));
        return $this->ok('Profile saved.');
    }

    public function password(Request $r)
    {
        $r->validate(['current' => 'required', 'password' => ['required', 'confirmed', Password::defaults()]]);
        if (! Hash::check($r->current, $r->user()->password)) return back()->withErrors(['current' => 'That is not your current password.']);
        if (Hash::check($r->password, $r->user()->password)) return back()->withErrors(['password' => 'Choose a password that is different from the current one.']);
        $forced = $r->user()->must_change_password;
        $r->user()->forceFill(['password' => $r->password, 'must_change_password' => false])->save();
        DB::table('sessions')->where('user_id', $r->user()->id)->where('id', '!=', $r->session()->getId())->delete();
        Audit::log('password.changed', $r->user());
        return $forced ? $this->ok('Password saved. Welcome!', route('app.home')) : $this->ok('Password changed. Other devices were signed out.');
    }

    public function twoFactor(Request $r)
    {
        $u = $r->user();
        if ($r->input('do') === 'start') {
            if (! $u->hasTwoFactor()) $u->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
            return redirect()->route('app.profile')->withFragment('security');
        }
        if ($r->input('do') === 'confirm') {
            if (! $u->two_factor_secret || $u->hasTwoFactor() || ! $u->verifyTwoFactor((string) $r->code)) return back()->withErrors(['code' => 'That code is not valid.']);
            $u->forceFill(['two_factor_confirmed_at' => now()])->save();
            Audit::log('2fa.enabled', $u);
            return back()->with('codes', $u->newRecoveryCodes())->with('ok', 'Two-step sign-in is on.');
        }
        if (! Hash::check((string) $r->password, $u->password)) return back()->withErrors(['password' => 'That password is not correct.']);
        $u->forceFill(['two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        Audit::log('2fa.disabled', $u);
        return $this->ok('Two-step sign-in is off.');
    }

    public function sessions(Request $r)
    {
        DB::table('sessions')->where('user_id', $r->user()->id)->where('id', '!=', $r->session()->getId())->delete();
        $r->user()->forceFill(['remember_token' => \Illuminate\Support\Str::random(60)])->save();
        return $this->ok('Signed out everywhere else.');
    }

    public function token(Request $r)
    {
        $r->validate(['name' => 'required|string|max:60']);
        abort_unless(app(\App\Services\SubscriptionService::class)->has('api'), 402);
        $t = $r->user()->createToken($r->name, ['tenant:'.Tenancy::current()->id()], now()->addYear());
        return back()->with('token', $t->plainTextToken);
    }

    public function revokeToken(Request $r, int $id) { $r->user()->tokens()->whereKey($id)->delete(); return $this->ok('Token revoked.'); }

    public function leave(Request $r)
    {
        $d = $r->validate(['type' => 'required|in:annual,sick,maternity,paternity,unpaid,other', 'starts_on' => 'required|date', 'ends_on' => 'required|date|after_or_equal:starts_on', 'reason' => 'nullable|string|max:250']);
        $e = Employee::withoutGlobalScopes()->where(['tenant_id' => Tenancy::current()->id(), 'user_id' => $r->user()->id])->firstOrFail();
        LeaveRequest::create($d + ['employee_id' => $e->id]);
        return $this->ok('Leave request sent.');
    }

    public function switch(Request $r)
    {
        if ($r->filled('tenant_id')) { // SetTenant checks membership on the next request and ignores anything else
            $r->session()->put('tenant_id', (int) $r->tenant_id);
            $r->session()->forget('property_id');
        }
        if ($r->filled('property_id')) $r->session()->put('property_id', (int) $r->property_id);
        return $r->filled('tenant_id') ? redirect()->route('app.home') : (str_ends_with(strtok(url()->previous(), '?'), '/app') ? redirect()->route('app.home', ['view' => (int) $r->property_id]) : back());
    }
}
