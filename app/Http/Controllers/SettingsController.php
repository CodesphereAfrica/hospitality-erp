<?php

namespace App\Http\Controllers;

use App\Jobs\BuildExport;
use App\Models\ExportJob;
use App\Models\Integration;
use App\Models\IntegrationLog;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Property;
use App\Models\Role;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SupportTicket;
use App\Models\Currency;
use App\Services\DomainException;
use App\Services\Integrations;
use App\Services\OnboardingService;
use App\Services\Payments\GatewayFactory;
use App\Services\ReportService;
use App\Services\SubscriptionService;
use App\Services\TenantFiles;
use App\Support\Audit;
use App\Support\Permissions;
use App\Support\Sequence;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SettingsController extends Controller
{
    public const SETTINGS = ['prices_include_tax' => 'bool', 'require_id' => 'bool', 'auto_no_show' => 'bool', 'allow_self_approval' => 'bool', 'quiet_from' => 'integer|between:0,23', 'quiet_to' => 'integer|between:0,23', 'loyalty_spend_per_point' => 'numeric|min:0', 'loyalty_point_value' => 'numeric|min:0', 'loyalty_expiry_months' => 'integer|min:0|max:120', 'overtime_multiplier' => 'numeric|min:1|max:5', 'hours_per_month' => 'numeric|min:1|max:400', 'working_days' => 'integer|min:1|max:31',
        'prefix_invoice' => 'string|max:12', 'prefix_proforma' => 'string|max:12', 'prefix_credit_note' => 'string|max:12', 'prefix_receipt' => 'string|max:12', 'prefix_reservation' => 'string|max:6', 'thousands_sep' => 'string|max:1', 'decimal_sep' => 'in:.,","', 'currency_position' => 'in:before,after', 'date_format' => 'in:d M Y,d/m/Y,m/d/Y,Y-m-d', 'document_footer' => 'string|max:500', 'invoice_terms' => 'string|max:2000'];

    public function company() { return view('app.settings.company', ['t' => Tenancy::current()->tenant(), 'allCurrencies' => Currency::where('is_active', true)->orderBy('code')->get()]); }

    public function saveCompany(Request $r, OnboardingService $on)
    {
        $t = Tenancy::current()->tenant();
        $d = $r->validate(['name' => 'required|string|max:120', 'trading_name' => 'nullable|string|max:120', 'registration_number' => 'nullable|string|max:60', 'tax_id' => 'nullable|string|max:40', 'email' => 'nullable|email', 'phone' => 'nullable|string|max:30', 'whatsapp' => 'nullable|string|max:30', 'website' => 'nullable|url:http,https', 'address' => 'nullable|string|max:190', 'city' => 'nullable|string|max:80', 'region' => 'nullable|string|max:80', 'timezone' => 'required|timezone', 'locale' => ['required', Rule::in(array_keys(config('erp.locales')))], 'brand_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'], 'description' => 'nullable|string|max:3000', 'logo' => 'nullable|image|mimes:png,jpg,jpeg,webp|max:2048', 'currencies' => 'array', 'currencies.*' => [Rule::exists('currencies', 'code')], 'currency' => ['required', Rule::exists('currencies', 'code')]]);
        $s = $t->settings;
        $rules = [];
        foreach (self::SETTINGS as $k => $rule) if ($rule !== 'bool') $rules["settings.$k"] = "nullable|$rule";
        $in = $r->validate($rules)['settings'] ?? [];
        foreach (self::SETTINGS as $k => $rule) { if ($rule === 'bool') $s[$k] = $r->boolean("settings.$k"); elseif (array_key_exists($k, $in)) { if ($in[$k] === null) unset($s[$k]); else $s[$k] = $in[$k]; } }
        if ($d['currency'] !== $t->currency && \App\Models\JournalEntry::withoutGlobalScopes()->where('tenant_id', $t->id)->exists()) throw new DomainException('The accounting currency cannot change after transactions have been posted.');
        $s['currencies'] = array_values(array_unique([$d['currency'], ...($d['currencies'] ?? [])]));
        unset($d['currencies'], $d['logo']);
        $before = $t->only(array_keys($d));
        $old = $t->logo_path;
        if ($r->hasFile('logo')) $d['logo_path'] = TenantFiles::put($r->file('logo'), 'branding');
        elseif ($r->boolean('remove_logo')) $d['logo_path'] = null;
        DB::transaction(function () use ($t, $d, $s, $on) {
            $t->update($d + ['settings' => $s]);
            foreach ($s['currencies'] as $c) $on->cashAccounts($c, $c === $t->currency);
        });
        if ($old && array_key_exists('logo_path', $d)) Storage::delete($old);
        Audit::log('company.updated', $t, ['before' => $before, 'after' => $d]);
        return $this->ok('Company settings saved.');
    }

    // ---- Users and roles ----

    public function users() { return view('app.settings.users', ['members' => Membership::with('user', 'role')->get(), 'roles' => Role::orderBy('id')->get(), 'invites' => Invitation::with('role')->whereNull('accepted_at')->where('expires_at', '>', now())->get(), 'props' => Property::all()]); }

    /** Nobody can hand out more access than they have. */
    private function assertMayGrant(Request $r, array $permissions, ?array $propertyIds): void
    {
        $me = Tenancy::current()->membership();
        if (in_array('*', $me->role->permissions, true)) return;
        if (in_array('*', $permissions, true) || array_diff($permissions, $me->role->permissions)) throw new DomainException('You cannot give someone permissions you do not have.');
        if ($me->property_ids && (! $propertyIds || array_diff($propertyIds, $me->property_ids))) throw new DomainException('You cannot give access to properties you do not manage.');
    }

    /** Access has to be stated: every property, or a list with at least one in it. */
    private const ACCESS = ['access' => 'required|in:all,some', 'property_ids' => 'exclude_unless:access,some|required|array|min:1'];
    private const ACCESS_TEXT = ['access.required' => 'Choose which properties this person can use.', 'property_ids.required' => 'Tick at least one property.'];

    private function chosen(array $d): ?array { return $d['access'] === 'some' ? array_values(array_unique(array_map('intval', $d['property_ids']))) : null; }

    /** Create an account on the spot with a temporary password, or send an invitation. */
    public function addUser(Request $r)
    {
        if ($r->input('how') === 'invite') return $this->invite($r);
        $d = $r->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:190', 'phone' => 'nullable|string|max:30', 'password' => ['required', \Illuminate\Validation\Rules\Password::defaults()], 'role_id' => $this->mine(Role::class), 'property_ids.*' => $this->mine(Property::class)] + self::ACCESS, self::ACCESS_TEXT);
        $email = strtolower($d['email']);
        if (\App\Models\User::where('email', $email)->exists()) throw new DomainException('This email already has an account. Send an invitation instead.');
        $role = Role::find($d['role_id']);
        $ids = $this->chosen($d);
        $this->assertMayGrant($r, $role->permissions, $ids);
        app(SubscriptionService::class)->assertLimit('users');
        DB::transaction(function () use ($d, $email, $role, $ids) {
            $u = \App\Models\User::create(['name' => $d['name'], 'email' => $email, 'phone' => $d['phone'] ?? null, 'password' => $d['password'], 'locale' => Tenancy::current()->tenant()->locale]);
            $u->forceFill(['must_change_password' => true])->save();
            Membership::create(['user_id' => $u->id, 'role_id' => $role->id, 'property_ids' => $ids]);
        });
        return $this->ok("{$d['name']} can now sign in with {$email} and the temporary password. They will choose their own at first sign-in.");
    }

    public function invite(Request $r)
    {
        $d = $r->validate(['email' => 'required|email|max:190', 'role_id' => $this->mine(Role::class), 'property_ids.*' => $this->mine(Property::class)] + self::ACCESS, self::ACCESS_TEXT);
        $role = Role::find($d['role_id']);
        $ids = $this->chosen($d);
        $this->assertMayGrant($r, $role->permissions, $ids);
        app(SubscriptionService::class)->assertLimit('users');
        $token = Str::random(48);
        Invitation::where('email', strtolower($d['email']))->whereNull('accepted_at')->delete();
        Invitation::create(['email' => strtolower($d['email']), 'role_id' => $role->id, 'property_ids' => $ids, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addDays(7), 'invited_by' => $r->user()->id]);
        $url = route('invitation', $token);
        $t = Tenancy::current()->tenant();
        try { Mail::html(view('mail.platform', ['subject' => "Join {$t->display_name}", 'body' => "{$r->user()->name} invited you to {$t->display_name} as {$role->name}.", 'url' => $url, 'button' => 'Accept invitation'])->render(), fn ($m) => $m->to($d['email'])->subject("Join {$t->display_name}")); } catch (\Throwable $e) { report($e); }
        return back()->with('ok', 'Invitation sent. You can also share the link below; it works once and expires in 7 days.')->with('link', $url);
    }

    public function member(Request $r, Membership $member)
    {
        $d = $r->validate(['role_id' => $this->mine(Role::class), 'property_ids.*' => $this->mine(Property::class)] + self::ACCESS, self::ACCESS_TEXT);
        if ((int) $member->user_id === (int) $r->user()->id) throw new DomainException('Ask someone else to change your own access.');
        $ids = $this->chosen($d);
        $this->assertMayGrant($r, $member->role->permissions, null);
        $this->assertMayGrant($r, Role::find($d['role_id'])->permissions, $ids);
        $active = $r->boolean('is_active');
        if ($active && ! $member->is_active) app(SubscriptionService::class)->assertLimit('users');
        $owner = Role::where('name', 'Organization Owner')->value('id');
        if ($member->role_id === $owner && ($d['role_id'] != $owner || ! $active) && Membership::where(['role_id' => $owner, 'is_active' => true])->count() <= 1) throw new DomainException('There must be at least one owner.');
        $member->update(['role_id' => $d['role_id'], 'property_ids' => $ids, 'is_active' => $active]);
        return $this->ok('Access updated.');
    }

    public function role(Request $r, ?Role $role = null)
    {
        $d = $r->validate(['name' => 'required|string|max:60', 'permissions' => 'required|array|min:1', 'permissions.*' => Rule::in(Permissions::all())]);
        if ($role?->exists && ($role->name === 'Organization Owner' || $role->id === Tenancy::current()->membership()->role_id)) throw new DomainException('This role cannot be edited.');
        $this->assertMayGrant($r, $d['permissions'], null);
        ($role?->exists ? $role : new Role)->fill(['name' => $d['name'], 'permissions' => array_values($d['permissions'])])->save();
        return $this->ok('Role saved.');
    }

    // ---- Integrations ----

    public function integrations()
    {
        $t = Tenancy::current()->tenant();
        return view('app.settings.integrations', ['catalog' => array_filter(Integrations::CATALOG, fn ($d) => ! isset($d['country']) || $d['country'] === $t->country), 'rows' => Integration::get()->keyBy('provider'), 'logs' => IntegrationLog::latest('id')->limit(30)->get(), 'webhook' => fn ($p) => route('webhooks.pay', [$t->slug, $p])]);
    }

    public function saveIntegration(Request $r, string $provider, Integrations $svc)
    {
        $r->validate(['c' => 'array', 'c.*' => 'nullable|string|max:2000']);
        $i = $svc->save($provider, $r->input('c', []), $r->boolean('is_active'));
        if ($r->input('do') === 'test') return $svc->test($i) ? $this->ok('Connected.') : back()->with('error', 'Connection failed: '.$i->last_error);
        return $this->ok('Integration saved.');
    }

    // ---- Subscription ----

    public function subscription(SubscriptionService $svc)
    {
        $s = $svc->current()->load('plan', 'nextPlan');
        return view('app.settings.subscription', ['s' => $s, 'plans' => Plan::where(['is_public' => true, 'is_active' => true])->orderBy('sort')->get(), 'usage' => collect(Plan::LIMITS)->map(fn ($l, $k) => [$l, $svc->usage($k), $s->limit($k)]), 'invoices' => SubscriptionInvoice::where('tenant_id', $s->tenant_id)->latest('id')->limit(24)->get(), 'providers' => app(GatewayFactory::class)->platformProviders()]);
    }

    public function choosePlan(Request $r, SubscriptionService $svc)
    {
        abort_unless($r->user()->allowed('subscription.manage'), 403);
        $s = $svc->current();
        if ($r->input('do') === 'cancel') { $s->update(['cancel_at_period_end' => true]); Audit::log('subscription.cancel_requested', $s); return $this->ok('Your subscription will end when the current period does. Your data stays available to view and export.'); }
        if ($r->input('do') === 'resume') { $s->update(['cancel_at_period_end' => false]); return $this->ok('Your subscription will renew.'); }
        $d = $r->validate(['plan_id' => ['required', Rule::exists('plans', 'id')->where('is_active', true)->where('is_public', true)], 'interval' => ['required', Rule::in(array_keys(Plan::INTERVALS))]]);
        $plan = Plan::find($d['plan_id']);
        foreach (['properties', 'rooms', 'users', 'employees'] as $k) if (($l = $plan->limits[$k] ?? null) !== null && $svc->usage($k) > $l) throw new DomainException("You use {$svc->usage($k)} ".strtolower(Plan::LIMITS[$k]).", but {$plan->name} allows $l.");
        $inv = $svc->invoice($s, $plan, $d['interval']);
        Audit::log('subscription.plan_chosen', $s, [], $plan->name);
        return $this->ok("Invoice {$inv->number} is ready. The change takes effect when it is paid.");
    }

    public function paySubscription(Request $r, SubscriptionInvoice $invoice, SubscriptionService $svc)
    {
        abort_unless($invoice->tenant_id === Tenancy::current()->id() && $r->user()->allowed('subscription.manage'), 404);
        $d = $r->validate(['provider' => ['required', Rule::in(app(GatewayFactory::class)->platformProviders())], 'payer' => 'nullable|string|max:30']);
        [$p, $url] = $svc->pay($invoice, $d['provider'], $d['payer'] ?? null, route('app.subscription.return', 'INTENT'));
        if ($p->status === 'failed') throw new DomainException($p->error ?? 'The payment could not be started.');
        return $url ? redirect()->away($url) : $this->ok('Approve the payment on your phone. This page updates when it is confirmed.');
    }

    public function subscriptionReturn(string $reference, SubscriptionService $svc)
    {
        $p = SubscriptionPayment::where(['reference' => $reference, 'tenant_id' => Tenancy::current()->id()])->firstOrFail();
        $svc->verify($p);
        return redirect()->route('app.subscription')->with($p->status === 'failed' ? 'error' : 'ok', ['succeeded' => 'Payment confirmed. Thank you.', 'pending' => 'We are waiting for the provider to confirm your payment.', 'failed' => 'The payment did not go through.'][$p->status]);
    }

    // ---- Support, audit, reports, files ----

    public function support() { return view('app.settings.support', ['rows' => SupportTicket::with('user')->latest('id')->paginate(20)]); }

    public function ticket(Request $r, ?SupportTicket $ticket = null)
    {
        if ($r->isMethod('get')) return view('app.settings.ticket', ['t' => $ticket->load('messages')]);
        $d = $r->validate(['subject' => $ticket?->exists ? 'nullable' : 'required|string|max:150', 'priority' => 'nullable|in:low,normal,high,urgent', 'body' => 'required|string|max:5000', 'file' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:4096']);
        $path = $r->hasFile('file') ? TenantFiles::put($r->file('file'), 'support') : null;
        $ticket = DB::transaction(function () use ($r, $d, $ticket, $path) {
            $ticket = $ticket?->exists ? $ticket : SupportTicket::create(['number' => Sequence::next('ticket', 'T', 5), 'user_id' => $r->user()->id, 'subject' => $d['subject'], 'priority' => $d['priority'] ?? 'normal']);
            $ticket->messages()->create(['author_type' => 'customer', 'author_id' => $r->user()->id, 'author_name' => $r->user()->name, 'body' => $d['body'], 'attachment_path' => $path]);
            $ticket->update(['status' => 'open']);
            return $ticket;
        });
        return $this->ok('Message sent.', route('app.support.show', $ticket));
    }

    public function audit(Request $r)
    {
        $rows = DB::table('audit_logs')->where('tenant_id', Tenancy::current()->id())->when($r->action, fn ($q, $v) => $q->where('action', 'like', "$v%"))->when($r->type, fn ($q, $v) => $q->where('subject_type', $v))->when($r->id, fn ($q, $v) => $q->where('subject_id', $v))->orderByDesc('id')->paginate(40)->withQueryString();
        return view('app.settings.audit', ['rows' => $rows, 'users' => \App\Models\User::whereIn('id', collect($rows->items())->pluck('user_id')->filter())->pluck('name', 'id')]);
    }

    public function reports(Request $r, ?string $report = null)
    {
        $list = array_filter(ReportService::LIST, fn ($x) => $r->user()->allowed($x[1]));
        if (! $report) return view('app.reports.index', ['list' => $list, 'exports' => ExportJob::where('user_id', $r->user()->id)->latest('id')->limit(15)->get()]);
        abort_unless(isset($list[$report]), 403);
        $f = $this->filters($r);
        return view('app.reports.show', ['key' => $report, 'r' => app(ReportService::class)->run($report, $f), 'types' => \App\Models\RoomType::all()]);
    }

    private function filters(Request $r): array
    {
        $f = array_filter($r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from', 'property_id' => $this->mine(Property::class, true), 'room_type_id' => $this->mine(\App\Models\RoomType::class, true), 'currency' => 'nullable|string|size:3']));
        if (isset($f['from']) && \Carbon\Carbon::parse($f['from'])->diffInDays($f['to'] ?? now()) > 1100) throw new DomainException('Choose a range of three years or less.');
        return $f;
    }

    public function export(Request $r, string $report)
    {
        abort_unless(isset(ReportService::LIST[$report]) && $r->user()->allowed(ReportService::LIST[$report][1]) && $r->user()->allowed('reports.export'), 403);
        $fmt = $r->validate(['format' => 'required|in:csv,xlsx,pdf'])['format'];
        $j = ExportJob::create(['user_id' => $r->user()->id, 'report' => $report, 'format' => $fmt, 'params' => $this->filters($r)]);
        BuildExport::dispatch($j->tenant_id, $j->id);
        Audit::log('report.exported', $j, [], "$report as $fmt");
        return $this->ok('Your export is being prepared. It appears here when ready.', route('app.reports'));
    }

    public function download(Request $r, ExportJob $export)
    {
        abort_unless((int) $export->user_id === (int) $r->user()->id && $export->status === 'ready' && $r->user()->allowed(ReportService::LIST[$export->report][1]), 404);
        abort_unless(TenantFiles::owns($export->path) && Storage::exists($export->path), 404);
        return Storage::download($export->path, "{$export->report}-".$export->created_at->toDateString().".{$export->format}");
    }

    /** Everything the organization owns, as one JSON file per table. Secrets are left out. */
    public function dataExport(Request $r)
    {
        abort_unless($r->user()->allowed('subscription.manage'), 403);
        $id = Tenancy::current()->id();
        $file = tempnam(sys_get_temp_dir(), 'exp');
        $zip = new \ZipArchive;
        $zip->open($file, \ZipArchive::OVERWRITE);
        $tables = collect(DB::select("select table_name t from information_schema.columns where table_schema = database() and column_name = 'tenant_id'"))->pluck('t')->diff(['audit_logs', 'integrations', 'guest_sessions', 'invitations', 'number_sequences', 'webhook_events'])->sort();
        $tmp = [];
        foreach ($tables as $t) {
            $tmp[] = $x = tempnam(sys_get_temp_dir(), 'tbl');
            $h = fopen($x, 'w');
            foreach (DB::table($t)->where('tenant_id', $id)->orderBy(DB::getSchemaBuilder()->hasColumn($t, 'id') ? 'id' : 'tenant_id')->lazy(500) as $row) {
                $row = array_diff_key((array) $row, array_flip(['qr_token', 'public_token', 'pin']));
                foreach (['id_number', 'national_id', 'bank_account_number'] as $c) if (! empty($row[$c])) try { $row[$c] = \Illuminate\Support\Facades\Crypt::decryptString($row[$c]); } catch (\Throwable) { $row[$c] = null; }
                fwrite($h, json_encode($row, JSON_UNESCAPED_UNICODE)."\n");
            }
            fclose($h);
            $zip->addFile($x, "$t.jsonl");
        }
        $zip->addFromString('README.txt', "One file per kind of record, one JSON object per line.\nExported ".now()->toIso8601String());
        $zip->close();
        array_map('unlink', $tmp);
        Audit::log('data.exported');
        return response()->download($file, 'data-export-'.now()->toDateString().'.zip')->deleteFileAfterSend();
    }

    public function file(string $path)
    {
        abort_unless(TenantFiles::owns($path) && ! str_contains($path, '/exports/') && Storage::exists($path), 404);
        return Storage::response($path, null, ['Cache-Control' => 'private, max-age=3600', 'Content-Security-Policy' => "default-src 'none'"]);
    }
}
