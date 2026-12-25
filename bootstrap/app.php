<?php

use App\Http\Middleware\ApiTenant;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetTenant;
use App\Services\DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        $middleware->alias(['tenant' => SetTenant::class, 'api.tenant' => ApiTenant::class, 'perm' => RequirePermission::class, 'feature' => RequireFeature::class]);
        // The tenant must be known before any {model} in a URL is looked up.
        $middleware->prependToPriorityList(SubstituteBindings::class, SetTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, ApiTenant::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, RequirePermission::class); // permission before lookup
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireFeature::class);
        $middleware->preventRequestForgery(except: ['webhooks/*']);
        $middleware->redirectGuestsTo(fn (Request $r) => $r->is('platform*') ? route('platform.login') : route('login'));
        $middleware->redirectUsersTo(fn (Request $r) => $r->is('platform*') ? route('platform.home') : route('app.home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([DomainException::class]);
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $say = fn (Request $r, string $m, int $code = 422) => $r->is('api/*') || $r->expectsJson() ? response()->json(['message' => $m], $code) : back()->withInput($r->except('password', 'password_confirmation', '_token'))->with('error', $m);
        // A page left open too long, or too many tries, gets a sentence instead of an error screen.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, Request $r) use ($say) {
            if ($e->getStatusCode() === 419) return $say($r, 'This page was open for a long time. Please try again.', 419);
            if ($e->getStatusCode() === 429 && ! $r->isMethodSafe()) return $say($r, 'Too many tries. Wait a minute, then try again.', 429);
            return null;
        });
        $exceptions->render(fn (DomainException $e, Request $r) => $say($r, $e->getMessage()));
        $exceptions->render(function (UniqueConstraintViolationException $e, Request $r) use ($say) { report($e); return $say($r, 'A record with these details already exists.'); });
        $exceptions->render(function (QueryException $e, Request $r) use ($say) {
            return ($e->errorInfo[1] ?? 0) === 1451 ? $say($r, 'This record is in use and cannot be deleted. Deactivate it instead.') : null;
        });
    })->create();
