<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequirePermission
{
    public function handle(Request $r, Closure $next, string $permission)
    {
        abort_unless($r->user()?->allowed($permission), 403, 'You do not have permission to do this.');
        return $next($r);
    }
}
