@props(['title'])
<!DOCTYPE html>
<html lang="en">
<head><x-head :title="$title.' · '.config('erp.vendor')" brand="#26374f" /></head>
<body>
<header class="border-b border-line bg-surface"><div class="mx-auto flex max-w-[90rem] flex-wrap items-center gap-x-1 gap-y-2 px-4 py-2.5 lg:px-6">
    <a href="{{ route('platform.home') }}" class="mr-4 font-semibold">{{ config('erp.vendor') }}</a>
    @foreach (['platform.home' => 'Overview', 'platform.tenants' => 'Organizations', 'platform.plans' => 'Plans', 'platform.tickets' => 'Support', 'platform.system' => 'System'] as $n => $l)<a href="{{ route($n) }}" @class(['nav', 'on' => request()->routeIs($n)])>{{ $l }}</a>@endforeach
    <a href="{{ route('platform.profile') }}" class="nav ml-auto">{{ auth('platform')->user()->name }}</a><form method="post" action="{{ route('platform.logout') }}">@csrf<button class="nav">Sign out</button></form>
</div></header>
<main class="mx-auto max-w-[90rem] px-4 py-6 lg:px-6">
    @unless (auth('platform')->user()->hasTwoFactor())<div class="mb-4 rounded-lg bg-warnbg px-4 py-3 text-sm text-warn">Turn on two-step sign-in for this account. <a class="underline" href="{{ route('platform.profile') }}">Set it up</a></div>@endunless
    <x-flash />{{ $slot }}
</main>
</body>
</html>
