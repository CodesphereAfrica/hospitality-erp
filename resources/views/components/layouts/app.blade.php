@props(['title'])
@php
    use App\Support\Tenancy;
    $u = auth()->user();
    $nav = [
        'Front office' => [['app.home', 'Dashboard', 'layout-dashboard', 'dashboard.view'], ['app.desk', 'Front desk', 'concierge-bell', 'frontdesk.view'], ['app.rack', 'Room calendar', 'calendar-range', 'reservations.view'], ['app.reservations', 'Reservations', 'book-open', 'reservations.view'], ['list:guests', 'Guests', 'users', 'guests.view'], ['list:companies', 'Companies', 'building-2', 'guests.view'], ['app.requests', 'Guest requests', 'bell', 'services.view']],
        'Rooms' => [['app.housekeeping', 'Housekeeping', 'brush', 'housekeeping.view'], ['app.maintenance', 'Maintenance', 'wrench', 'maintenance.view'], ['list:rooms', 'Rooms', 'bed-double', 'rooms.view'], ['list:room-types', 'Room types', 'bed-double', 'rooms.view'], ['app.qr', 'Room codes', 'qr-code', 'rooms.manage', 'guest_portal'], ['list:lost-items', 'Lost and found', 'package', 'housekeeping.view'], ['list:assets', 'Assets', 'server', 'maintenance.view']],
        'Prices' => [['list:rate-plans', 'Rate plans', 'tags', 'rates.view'], ['list:rate-rules', 'Seasons and demand', 'calendar-range', 'rates.view', 'revenue'], ['list:promo-codes', 'Promo codes', 'megaphone', 'rates.view']],
        'Restaurant' => [['app.pos', 'Orders', 'utensils', 'pos.view', 'pos'], ['app.kitchen', 'Kitchen', 'chef-hat', 'pos.view', 'pos'], ['list:menu-items', 'Menu', 'book-open', 'pos.view', 'pos'], ['list:outlets', 'Outlets', 'building-2', 'pos.approve', 'pos'], ['list:recipes', 'Recipes', 'package', 'inventory.view', 'pos']],
        'Stock' => [['app.stock', 'Stock', 'package', 'inventory.view', 'inventory'], ['app.purchasing', 'Purchasing', 'shopping-cart', 'procurement.view', 'inventory'], ['list:inventory-items', 'Items', 'tags', 'inventory.view', 'inventory'], ['list:warehouses', 'Stores', 'building-2', 'inventory.view', 'inventory'], ['list:suppliers', 'Suppliers', 'users', 'procurement.view', 'inventory']],
        'Finance' => [['app.payments', 'Payments', 'wallet', 'payments.view'], ['app.invoices', 'Invoices', 'receipt', 'invoices.view'], ['app.expenses', 'Expenses', 'credit-card', 'accounting.view', 'accounting'], ['app.journal', 'Journal', 'file-text', 'accounting.view', 'accounting'], ['app.statements', 'Statements', 'landmark', 'accounting.view', 'accounting'], ['app.bank', 'Bank matching', 'landmark', 'accounting.view', 'accounting'], ['list:exchange-rates', 'Exchange rates', 'coins', 'accounting.view'], ['list:accounts', 'Chart of accounts', 'file-text', 'accounting.view', 'accounting'], ['list:bank-accounts', 'Cash and bank', 'wallet', 'accounting.view'], ['list:budgets', 'Budgets', 'chart-column', 'accounting.view', 'accounting']],
        'People' => [['list:employees', 'Employees', 'user-round', 'hr.view', 'payroll'], ['list:shifts', 'Shifts', 'clock', 'hr.view', 'payroll'], ['list:attendance', 'Attendance', 'clock', 'hr.view', 'payroll'], ['app.leave', 'Leave', 'calendar-range', 'hr.view', 'payroll'], ['app.payroll', 'Payroll', 'badge-dollar-sign', 'payroll.view', 'payroll'], ['list:payroll-adjustments', 'Bonuses and deductions', 'coins', 'payroll.view', 'payroll'], ['list:departments', 'Departments', 'building-2', 'hr.view', 'payroll']],
        'Guests and marketing' => [['app.messages', 'Messages', 'message-square', 'communication.view'], ['list:automations', 'Automatic messages', 'bell', 'communication.view', 'automation'], ['list:message-templates', 'Templates', 'file-text', 'communication.view'], ['list:loyalty-tiers', 'Loyalty', 'star', 'loyalty.view'], ['app.feedback', 'Feedback', 'star', 'guests.view']],
        'Organization' => [['app.reports', 'Reports', 'chart-column', 'reports.view'], ['list:properties', 'My properties', 'building-2', 'settings.view'], ['app.settings', 'Settings', 'settings', 'settings.view'], ['list:taxes', 'Taxes', 'landmark', 'settings.view'], ['app.users', 'Users and roles', 'users', 'users.view'], ['app.integrations', 'Integrations', 'plug', 'integrations.view', 'integrations'], ['app.subscription', 'Subscription', 'credit-card', 'subscription.view'], ['app.audit', 'Audit trail', 'shield-check', 'audit.view'], ['app.support', 'Support', 'life-buoy', 'support.view']],
    ];
    $svc = app(\App\Services\SubscriptionService::class);
    $here = request()->route()->getName();
    $listKey = request()->route('key');
    $sub = $tenant->subscription;
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" @class(['dark' => $u->theme === 'dark'])>
<head><x-head :title="$title.' · '.$tenant->display_name" :brand="$tenant->brand_color" :icon="$tenant->logo_path ? route('app.file', $tenant->logo_path) : null" /></head>
<body x-data="{ side: false }">
<a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:left-2 focus:top-2 focus:z-50 btn">Skip to content</a>
<div class="lg:grid lg:grid-cols-[15.5rem_1fr]">
    <div x-show="side" x-cloak class="fixed inset-0 z-30 bg-black/50 lg:hidden" x-on:click="side = false"></div>
    <aside class="noprint fixed inset-y-0 left-0 z-40 w-62 -translate-x-full overflow-y-auto border-r border-line bg-surface p-3 transition-transform lg:sticky lg:top-0 lg:h-dvh lg:w-auto lg:translate-x-0" :class="side && 'translate-x-0!'" aria-label="Main">
        <a href="{{ route('app.home') }}" class="mb-3 flex items-center gap-2.5 px-2 py-1.5">
            @if ($tenant->logo_path)<img src="{{ route('app.file', $tenant->logo_path) }}" alt="" class="h-10 max-w-28 shrink-0 rounded object-contain">@else<span class="grid size-8 place-items-center rounded-lg bg-brand font-semibold text-brand-ink">{{ mb_substr($tenant->display_name, 0, 1) }}</span>@endif
            <span class="truncate font-semibold">{{ $tenant->display_name }}</span>
        </a>
        <nav class="space-y-1">
            @foreach ($nav as $group => $items)
                @php
                    $items = array_filter($items, fn ($i) => $u->allowed($i[3]) && (! isset($i[4]) || $svc->has($i[4])));
                    $is = fn ($i) => str_starts_with($i[0], 'list:') ? ($listKey === substr($i[0], 5)) : ($here === $i[0] || ($i[0] !== 'app.home' && str_starts_with($here, $i[0].'.')));
                    $open = $loop->first || collect($items)->contains($is);
                @endphp
                @if ($items)
                    <details @if ($open) open @endif class="group">
                        <summary class="flex min-h-9 list-none items-center justify-between rounded-lg px-2.5 text-sm font-medium hover:bg-sunk">{{ __($group) }}<i data-lucide="chevron-down" class="size-4 text-muted transition-transform group-open:rotate-180"></i></summary>
                        <div class="mb-2 mt-0.5 space-y-0.5">
                            @foreach ($items as $i)<a href="{{ str_starts_with($i[0], 'list:') ? route('app.resource', substr($i[0], 5)) : route($i[0]) }}" @class(['nav', 'on' => $is($i)]) @if ($is($i)) aria-current="page" @endif><i data-lucide="{{ $i[2] }}" class="size-4 shrink-0"></i>{{ __($i[1]) }}</a>@endforeach
                        </div>
                    </details>
                @endif
            @endforeach
        </nav>
    </aside>
    <div class="min-w-0">
        <header class="noprint sticky top-0 z-20 flex items-center gap-2 border-b border-line bg-surface px-4 py-2.5 lg:px-6">
            <button class="btn btn-sm lg:hidden" x-on:click="side = true" aria-label="Open menu"><i data-lucide="menu" class="size-4"></i></button>
            @if ($properties->isNotEmpty())
                <form method="post" action="{{ route('app.switch') }}">@csrf<select name="property_id" class="input max-w-44 sm:max-w-60" aria-label="Property" onchange="this.form.submit()">@foreach ($properties as $p)<option value="{{ $p->id }}" @selected($property?->id === $p->id)>{{ $p->name }}{{ $properties->count() > 1 && $p->city ? ', '.$p->city : '' }}</option>@endforeach</select></form>
            @endif
            @can('reservations.view')<form action="{{ route('app.reservations') }}" class="hidden flex-1 md:block"><input name="q" type="search" class="input max-w-sm" placeholder="{{ __('Find a booking, guest or phone number') }}" aria-label="Search bookings" value="{{ request()->routeIs('app.reservations') ? request('q') : '' }}"></form>@endcan
            <div class="ml-auto flex items-center gap-2">
                @can('reservations.manage')<a href="{{ route('app.reservations.create') }}" class="btn btn-primary"><i data-lucide="plus" class="size-4"></i><span class="hidden sm:inline">{{ __('New booking') }}</span></a>@endcan
                <div class="relative" x-data="bell('{{ route('app.pulse') }}')" x-on:keydown.escape="open = false">
                    <button class="btn px-2.5" x-on:click="open = !open" :aria-expanded="open" aria-label="Notifications"><i data-lucide="bell" class="size-4"></i><span x-cloak x-show="total" x-text="total" class="rounded-md bg-bad px-1.5 text-xs font-semibold text-surface"></span></button>
                    <div x-cloak x-show="open" x-on:click.outside="open = false" class="absolute right-0 mt-2 w-72 rounded-xl border border-line bg-surface p-2 shadow-lg"><template x-for="i in items" :key="i.url"><a :href="i.url" class="nav text-ink"><b x-text="i.count"></b><span x-text="i.label"></span></a></template><p x-show="!items.length" class="p-3 text-sm text-muted">Nothing is waiting for you.</p></div>
                </div>
                <div class="relative" x-data="{ open: false }" x-on:keydown.escape="open = false">
                    <button class="btn px-2.5" x-on:click="open = !open" :aria-expanded="open" aria-label="Your account"><i data-lucide="user-round" class="size-4"></i></button>
                    <div x-cloak x-show="open" x-on:click.outside="open = false" class="absolute right-0 mt-2 w-60 rounded-xl border border-line bg-surface p-2 shadow-lg">
                        <div class="px-2.5 pb-2 pt-1 text-sm"><div class="font-medium">{{ $u->name }}</div><div class="text-muted">{{ $membership->role->name }}</div></div>
                        <a href="{{ route('app.profile') }}" class="nav">{{ __('Profile and security') }}</a>
                        @php $others = Tenancy::current()->unscoped(fn () => $u->memberships()->with('tenant')->where('is_active', true)->where('tenant_id', '!=', $tenant->id)->get()); @endphp
                        @foreach ($others as $o)<form method="post" action="{{ route('app.switch') }}">@csrf<input type="hidden" name="tenant_id" value="{{ $o->tenant_id }}"><button class="nav w-full">Switch to {{ $o->tenant->display_name }}</button></form>@endforeach
                        <form method="post" action="{{ route('logout') }}">@csrf<button class="nav w-full">{{ __('Sign out') }}</button></form>
                    </div>
                </div>
            </div>
        </header>
        <main id="main" class="mx-auto max-w-[96rem] px-4 py-6 lg:px-6">
            @if (! $sub?->allowsWrites())<div role="alert" class="mb-4 rounded-lg bg-badbg px-4 py-3 text-sm text-bad"><b>Read-only.</b> Your subscription is {{ str_replace('_', ' ', $sub->status ?? 'missing') }}. Nothing has been deleted. @can('subscription.view')<a class="underline" href="{{ route('app.subscription') }}">Renew to continue</a>@endcan</div>
            @elseif ($sub->status === 'past_due')<div role="alert" class="mb-4 rounded-lg bg-warnbg px-4 py-3 text-sm text-warn">Payment is due. Pay by {{ $sub->grace_ends_at->format('d M Y') }} to keep full access. @can('subscription.view')<a class="underline" href="{{ route('app.subscription') }}">Pay now</a>@endcan</div>
            @elseif ($sub->status === 'trial' && $u->allowed('subscription.view') && $sub->trial_ends_at->lte(now()->addDays(5)))<div class="mb-4 rounded-lg bg-infobg px-4 py-3 text-sm text-info">Your free trial ends on {{ $sub->trial_ends_at->format('d M') }}. <a class="underline" href="{{ route('app.subscription') }}">Choose a plan</a></div>@endif
            @unless ($u->hasVerifiedEmail())<form method="post" action="{{ route('verification.send') }}" class="mb-4 rounded-lg bg-infobg px-4 py-3 text-sm text-info">@csrf Please confirm your email address. <button class="underline">Send the link again</button></form>@endunless
            @foreach ($announcements as $a)<div class="mb-4 rounded-lg bg-infobg px-4 py-3 text-sm text-info"><b>{{ $a->title }}</b> {{ $a->body }}</div>@endforeach
            <x-flash />
            {{ $slot }}
        </main>
    </div>
</div>
</body>
</html>
