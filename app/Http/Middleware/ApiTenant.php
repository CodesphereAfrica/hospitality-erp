<?php

namespace App\Http\Middleware;

use App\Models\Membership;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;

/** An API token is bound to one organization when it is created. */
class ApiTenant
{
    public function handle(Request $r, Closure $next)
    {
        $id = collect($r->user()->currentAccessToken()->abilities ?? [])->first(fn ($a) => str_starts_with($a, 'tenant:'));
        $m = $id ? Tenancy::current()->unscoped(fn () => Membership::with(['role' => fn ($q) => $q->withoutGlobalScopes(), 'tenant.subscription.plan'])->where(['tenant_id' => (int) substr($id, 7), 'user_id' => $r->user()->id, 'is_active' => true])->first()) : null;
        abort_if(! $m || $m->tenant->is_blocked, 403, 'This token no longer has access.');
        abort_unless($m->tenant->subscription?->hasFeature('api'), 402, 'API access is not part of your plan.');
        abort_if(! $r->isMethodSafe() && ! $m->tenant->subscription->allowsWrites(), 402, 'The subscription is not active.');
        Tenancy::current()->set($m->tenant, $m);
        auth()->guard('web')->setUser($r->user());
        return $next($r);
    }
}
