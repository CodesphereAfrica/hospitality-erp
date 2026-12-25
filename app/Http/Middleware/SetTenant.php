<?php

namespace App\Http\Middleware;

use App\Models\Announcement;
use App\Models\Membership;
use App\Models\Property;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;

/** The tenant comes from the signed-in user's own membership. Nothing in the request can name another one. */
class SetTenant
{
    private const ALWAYS = ['app.subscription*', 'app.support*', 'app.profile*', 'app.switch', 'app.reports.export', 'app.data-export'];

    public function handle(Request $r, Closure $next)
    {
        $ctx = Tenancy::current();
        $want = (int) $r->session()->get('tenant_id');
        $m = $ctx->unscoped(function () use ($r, $want) {
            $q = Membership::with(['role' => fn ($q) => $q->withoutGlobalScopes(), 'tenant.subscription.plan'])->where('user_id', $r->user()->id)->where('is_active', true);
            return (clone $q)->where('tenant_id', $want)->first() ?? $q->orderBy('id')->first();
        });
        if (! $m) return redirect()->route('no-access');
        abort_if($m->tenant->is_blocked, 403, 'This organization has been blocked. Contact support.');
        $r->session()->put('tenant_id', $m->tenant_id);
        $ctx->set($m->tenant, $m);
        app()->setLocale($r->user()->locale ?: $m->tenant->locale);

        \Illuminate\Support\Facades\Cookie::queue('org', $m->tenant->slug, 60 * 24 * 365); // so the sign-in page can show this hotel's logo
        if ($r->user()->must_change_password && ! $r->routeIs('app.profile.password')) return $r->expectsJson() ? response()->json(['message' => 'Choose a new password first.'], 403) : response()->view('app.must-change');

        $sub = $m->tenant->subscription;
        if (! $r->isMethodSafe() && ! $sub?->allowsWrites() && ! $r->routeIs(...self::ALWAYS)) {
            $msg = 'Your subscription is '.str_replace('_', ' ', $sub->status ?? 'missing').', so records are read-only. Renew under Subscription.';
            return $r->expectsJson() ? response()->json(['message' => $msg], 402) : back()->with('error', $msg);
        }
        $props = Property::where('is_active', true)->orderBy('name')->get();
        $pid = (int) $r->session()->get('property_id');
        View::share(['tenant' => $m->tenant, 'membership' => $m, 'properties' => $props, 'property' => $props->firstWhere('id', $pid) ?? $props->sortBy('id')->first(), 'announcements' => Announcement::live()->latest()->limit(2)->get()]);
        return $next($r);
    }
}
