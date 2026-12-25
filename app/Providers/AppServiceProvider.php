<?php

namespace App\Providers;

use App\Services\SubscriptionService;
use App\Support\Permissions;
use App\Support\Tenancy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Tenancy::class);
    }

    public function boot(): void
    {
        if ($p = config('erp.trusted_proxies')) \Illuminate\Http\Middleware\TrustProxies::at($p);
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        if (str_starts_with((string) config('app.url'), 'https://')) URL::forceScheme('https');
        \Illuminate\Support\Facades\Validator::resolver(fn ($t, $d, $r, $m, $a) => new \App\Support\NumberValidator($t, $d, $r, $m, $a));
        Password::defaults(fn () => Password::min(10)->letters()->numbers());
        foreach (Permissions::all() as $p) Gate::define($p, fn ($u) => $u instanceof \App\Models\User && $u->allowed($p));
        Blade::if('feature', fn (string $f) => Tenancy::current()->check() && app(SubscriptionService::class)->has($f));
        RateLimiter::for('login', fn (Request $r) => [Limit::perMinute(10)->by('ip:'.$r->ip()), Limit::perMinute(5)->by('id:'.strtolower((string) $r->input('email')).$r->ip())]);
        RateLimiter::for('portal', fn (Request $r) => Limit::perMinute(60)->by($r->ip()));
        RateLimiter::for('public', fn (Request $r) => Limit::perMinute(40)->by($r->ip()));
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by($r->user()?->currentAccessToken()?->id ?? $r->ip()));
    }
}
