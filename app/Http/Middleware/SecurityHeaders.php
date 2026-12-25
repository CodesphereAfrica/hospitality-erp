<?php

namespace App\Http\Middleware;

use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;

class SecurityHeaders
{
    public function handle(Request $r, Closure $next)
    {
        Tenancy::current()->set(null);
        $res = $next($r);
        $h = $res->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        // The booking widget is made to be embedded in a hotel's own site; nothing else may be framed.
        $h->set('Content-Security-Policy', ($r->is('widget/*') ? '' : "frame-ancestors 'self'; ")."default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self' ws: wss:; object-src 'none'; base-uri 'self'");
        if ($r->isSecure()) $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        if ($r->is('app*', 'platform*', 'room/*', 'login', 'register', 'two-step', 'reset-password/*')) $h->set('Cache-Control', 'no-store, private');
        return $res;
    }
}
