<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\BackupRun;
use App\Models\Plan;
use App\Models\SaasPromo;
use App\Models\StatutoryRule;
use App\Models\Subscription;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SupportTicket;
use App\Models\Tenant;
use App\Services\Integrations;
use App\Services\SubscriptionService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use PragmaRX\Google2FA\Google2FA;

/** CodeSphere Africa's own console. Sees subscriptions and usage counts, never guest or payroll records. */
class PlatformController extends Controller
{
    public function home()
    {
        $mrr = [];
        foreach (Subscription::with('plan')->where('status', 'active')->get() as $s) if ($p = $s->plan->price($s->currency, $s->interval)) $mrr[$s->currency] = Money::add($mrr[$s->currency] ?? 0, Money::div($p, Plan::INTERVALS[$s->interval]));
        $paid = SubscriptionInvoice::where('status', 'paid')->where('paid_at', '>=', now()->subMonths(11)->startOfMonth())->get()->groupBy('currency')->map(fn ($g) => $g->groupBy(fn ($i) => $i->paid_at->format('Y-m'))->map(fn ($x) => (float) Money::sum($x, 'amount')));
        return view('platform.home', ['mrr' => $mrr, 'paid' => $paid, 'status' => Subscription::groupBy('status')->selectRaw('status, count(*) n')->pluck('n', 'status'), 'tenants' => Tenant::count(), 'new' => Tenant::where('created_at', '>=', now()->subDays(30))->count(), 'failed' => SubscriptionPayment::where('status', 'failed')->where('created_at', '>=', now()->subDays(30))->count(),
            'lost' => Subscription::whereIn('status', ['cancelled', 'expired'])->where('updated_at', '>=', now()->subDays(30))->count(), 'tickets' => Tenancy::current()->unscoped(fn () => SupportTicket::where('status', 'open')->count()), 'jobs' => DB::table('failed_jobs')->count(), 'queue' => DB::table('jobs')->count(), 'backup' => BackupRun::latest('id')->first(), 'beat' => Cache::get('scheduler_beat')]);
    }

    public function tenants(Request $r) { return view('platform.tenants', ['rows' => Tenant::with('subscription.plan')->when($r->q, fn ($q, $v) => $q->where('name', 'like', "%$v%"))->when($r->status, fn ($q, $v) => $q->whereHas('subscription', fn ($q) => $q->where('status', $v)))->latest('id')->paginate(30)->withQueryString()]); }

    public function tenant(Tenant $tenant, SubscriptionService $svc)
    {
        $usage = Tenancy::current()->run($tenant, fn () => collect(Plan::LIMITS)->map(fn ($l, $k) => [$l, $svc->usage($k), $tenant->subscription->limit($k)]));
        return view('platform.tenant', ['t' => $tenant->load('subscription.plan'), 'usage' => $usage, 'plans' => Plan::where('is_active', true)->get(), 'invoices' => SubscriptionInvoice::where('tenant_id', $tenant->id)->latest('id')->get(), 'integrations' => Tenancy::current()->run($tenant, fn () => \App\Models\Integration::get(['provider', 'status', 'is_active']))]);
    }

    public function tenantAct(Request $r, Tenant $tenant, string $action, SubscriptionService $svc)
    {
        $s = $tenant->subscription;
        switch ($action) {
            case 'block': $tenant->update(['is_blocked' => ! $tenant->is_blocked]); Audit::log($tenant->is_blocked ? 'tenant.blocked' : 'tenant.unblocked', $tenant, [], $r->input('reason')); break;
            case 'status': $svc->setStatus($s, $r->validate(['status' => 'required|in:active,suspended,cancelled'])['status']); break;
            case 'trial': $s->update(['status' => 'trial', 'trial_ends_at' => now()->addDays((int) $r->validate(['days' => 'required|integer|between:1,180'])['days'])]); Audit::log('subscription.trial_extended', $s); break;
            case 'plan': $s->update($r->validate(['plan_id' => ['required', Rule::exists('plans', 'id')]])); Audit::log('subscription.plan_changed', $s); break;
            case 'paid': $inv = SubscriptionInvoice::where(['tenant_id' => $tenant->id, 'status' => 'open'])->findOrFail($r->integer('invoice_id')); $svc->markPaid($inv); Audit::log('invoice.marked_paid', $inv, [], $r->validate(['reference' => 'required|string|max:100'])['reference']); break;
            default: abort(404);
        }
        return $this->ok('Saved.');
    }

    public function plans() { return view('platform.plans', ['plans' => Plan::orderBy('sort')->get(), 'promos' => SaasPromo::latest('id')->get(), 'features' => Permissions::FEATURES, 'currencies' => \App\Models\Currency::pluck('code')]); }

    public function plan(Request $r, ?Plan $plan = null)
    {
        $d = $r->validate(['code' => ['required', 'alpha_dash', 'max:40', Rule::unique('plans')->ignore($plan?->id)], 'name' => 'required|max:60', 'description' => 'nullable|max:190', 'trial_days' => 'required|integer|between:0,180', 'grace_days' => 'required|integer|between:0,90', 'sort' => 'required|integer|between:0,999', 'features' => 'array', 'features.*' => Rule::in(array_keys(Permissions::FEATURES)), 'limits' => 'array', 'limits.*' => 'nullable|integer|min:0', 'prices' => 'required|array', 'prices.*' => 'array', 'prices.*.*' => 'nullable|money|numeric|min:0|max:99999999999']);
        $prices = [];
        foreach ($d['prices'] as $cur => $line) foreach (array_keys(Plan::INTERVALS) as $k) if (is_numeric($line[$k] ?? null)) $prices[strtoupper($cur)][$k] = $line[$k];
        if (! $prices) return back()->with('error', 'Enter at least one price.');
        $row = $plan?->exists ? $plan : new Plan;
        $row->fill(['prices' => $prices, 'limits' => array_map(fn ($v) => $v === null ? null : (int) $v, $d['limits'] ?? []), 'features' => $d['features'] ?? [], 'is_public' => $r->boolean('is_public'), 'is_active' => $r->boolean('is_active')] + $d)->save();
        Audit::log('plan.saved', $row);
        return $this->ok('Plan saved.');
    }

    public function promo(Request $r) { SaasPromo::create($r->validate(['code' => 'required|alpha_dash|uppercase|max:30|unique:saas_promos,code', 'percent' => 'required|numeric|between:1,100', 'max_uses' => 'nullable|integer|min:1', 'expires_on' => 'nullable|date|after:today'])); return $this->ok('Promo code created.'); }

    public function tickets() { return Tenancy::current()->unscoped(fn () => view('platform.tickets', ['rows' => SupportTicket::with('tenant.subscription.plan', 'user')->orderByRaw("field(status,'open','answered','closed')")->orderByRaw("field(priority,'urgent','high','normal','low')")->latest('id')->paginate(30)])->render()); }

    public function ticket(Request $r, int $id)
    {
        return Tenancy::current()->unscoped(function () use ($r, $id) {
            $t = SupportTicket::with('tenant', 'messages', 'user')->findOrFail($id);
            if ($r->isMethod('get')) return view('platform.ticket', ['t' => $t])->render();
            $d = $r->validate(['body' => 'required|string|max:5000', 'status' => 'required|in:open,answered,closed']);
            Tenancy::current()->run($t->tenant, fn () => $t->messages()->create(['author_type' => 'support', 'author_id' => auth('platform')->id(), 'author_name' => auth('platform')->user()->name, 'body' => $d['body']]));
            $t->update(['status' => $d['status'], 'first_response_at' => $t->first_response_at ?? now()]);
            return $this->ok('Reply sent.');
        });
    }

    public function attachment(int $message)
    {
        $m = Tenancy::current()->unscoped(fn () => \App\Models\TicketMessage::findOrFail($message));
        abort_unless($m->attachment_path && Storage::exists($m->attachment_path), 404);
        return Storage::response($m->attachment_path);
    }

    public function system()
    {
        return view('platform.system', ['announcements' => Announcement::latest('id')->limit(20)->get(), 'failed' => DB::table('failed_jobs')->latest('id')->limit(30)->get(), 'backups' => BackupRun::latest('id')->limit(15)->get(), 'audit' => DB::table('audit_logs')->whereNotNull('platform_admin_id')->latest('id')->limit(30)->get(), 'rules' => StatutoryRule::orderBy('country')->orderBy('effective_from')->get(), 'gateways' => array_filter(Integrations::CATALOG, fn ($d) => $d['category'] === 'payments'), 'on' => DB::table('platform_settings')->where('key', 'like', 'gateway:%')->pluck('key')->all()]);
    }

    public function announce(Request $r) { Announcement::create($r->validate(['title' => 'required|max:120', 'body' => 'required|max:2000', 'kind' => 'required|in:announcement,maintenance', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date'])); return $this->ok('Announcement published.'); }

    public function rule(Request $r)
    {
        $d = $r->validate(['country' => 'required|alpha|size:2|uppercase', 'effective_from' => 'required|date', 'label' => 'required|max:120', 'source' => 'required|max:190', 'config' => 'required|json']);
        $c = json_decode($d['config'], true);
        if (! is_array($c) || array_diff(array_keys($c), ['income_tax', 'contributions', 'net_contributions'])) return back()->withInput()->with('error', 'The rules need income_tax, contributions and net_contributions.');
        try { app(\App\Services\PayrollService::class)->compute(['basic' => '1000000', 'transport' => '0'], $c, 'USD'); } catch (\Throwable $e) { return back()->withInput()->with('error', 'These rules do not calculate: '.$e->getMessage()); }
        $row = StatutoryRule::updateOrCreate(['country' => $d['country'], 'effective_from' => $d['effective_from']], ['config' => $c] + $d);
        Audit::log('statutory_rule.saved', $row);
        return $this->ok('Payroll rules saved. Approved payrolls keep the rules they were calculated with.');
    }

    public function gateway(Request $r, string $provider)
    {
        $def = Integrations::CATALOG[$provider] ?? abort(404);
        $old = DB::table('platform_settings')->where('key', "gateway:$provider")->value('value');
        $c = $old ? json_decode(Crypt::decryptString($old), true) : $def['defaults'];
        if (! $r->boolean('on')) { DB::table('platform_settings')->where('key', "gateway:$provider")->delete(); return $this->ok('Turned off.'); }
        foreach ($def['fields'] as $f => $l) { $k = ltrim($f, '*'); if ($r->filled("c.$k")) $c[$k] = trim((string) $r->input("c.$k")); }
        DB::table('platform_settings')->updateOrInsert(['key' => "gateway:$provider"], ['value' => Crypt::encryptString(json_encode($c))]);
        Audit::log('platform.gateway_saved', null, [], $provider);
        return $this->ok('Saved.');
    }

    public function retry(Request $r) { Artisan::call('queue:retry', ['id' => [$r->validate(['id' => 'required|string|max:60'])['id']]]); return $this->ok('Job queued again.'); }

    public function profile()
    {
        $u = auth('platform')->user();
        if (! $u->hasTwoFactor() && ! $u->two_factor_secret) $u->forceFill(['two_factor_secret' => (new Google2FA)->generateSecretKey(32)])->save();
        return view('platform.profile', ['u' => $u, 'qr' => $u->hasTwoFactor() ? null : ProfileController::qr((new Google2FA)->getQRCodeUrl(config('app.name').' Admin', $u->email, $u->two_factor_secret))]);
    }

    public function twoFactor(Request $r)
    {
        $u = auth('platform')->user();
        if ($u->hasTwoFactor() || ! $u->verifyTwoFactor((string) $r->code)) return back()->withErrors(['code' => 'That code is not valid.']);
        $u->forceFill(['two_factor_confirmed_at' => now()])->save();
        Audit::log('2fa.enabled', $u);
        return back()->with('codes', $u->newRecoveryCodes())->with('ok', 'Two-step sign-in is on.');
    }
}
