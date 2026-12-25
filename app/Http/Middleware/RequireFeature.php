<?php

namespace App\Http\Middleware;

use App\Services\SubscriptionService;
use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;

class RequireFeature
{
    public function handle(Request $r, Closure $next, string $feature)
    {
        if (! app(SubscriptionService::class)->has($feature)) {
            $msg = Permissions::FEATURES[$feature].' is not part of your current plan.';
            return $r->expectsJson() ? response()->json(['message' => $msg], 402) : redirect()->route('app.subscription')->with('error', $msg);
        }
        return $next($r);
    }
}
