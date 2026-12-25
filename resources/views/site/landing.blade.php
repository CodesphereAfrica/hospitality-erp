<!DOCTYPE html>
<html lang="en">
<head><x-head :title="config('app.name').' · Run your whole guest house in one place'" /><meta name="description" content="Bookings, front desk, restaurant, housekeeping, accounting and payroll for hotels, guesthouses and lodges."></head>
<body>
<header class="mx-auto flex max-w-6xl items-center gap-3 px-4 py-4"><img src="/icon.svg" alt="" class="size-8"><span class="font-semibold">{{ config('app.name') }}</span><a class="btn ml-auto" href="{{ route('login') }}">Sign in</a><a class="btn btn-primary" href="{{ route('register') }}">Start free</a></header>
<main>
    <section class="mx-auto max-w-6xl px-4 pb-14 pt-12 sm:pt-20"><h1 class="max-w-3xl text-4xl! leading-tight sm:text-5xl!">From the first booking to the closing balance sheet</h1><p class="mt-5 max-w-xl text-lg text-muted">One system for reservations, front desk, restaurant, housekeeping, stock, accounts and payroll. Take francs, dollars and euros, and keep the books right in all of them.</p><a class="btn btn-primary mt-7 px-5 py-3 text-base" href="{{ route('register') }}">Start free</a></section>
    <section class="border-y border-line bg-surface"><div class="mx-auto grid max-w-6xl gap-x-10 gap-y-8 px-4 py-12 sm:grid-cols-2 lg:grid-cols-3">
        @foreach (['A room is sold once' => 'Desk, website and phone bookings draw on the same live calendar. The database itself refuses a double booking.', 'Guests order from their room' => 'They scan the code on the desk, enter their PIN and order dinner, towels or a taxi. It lands on their bill.', 'Rooms go back on sale when ready' => 'Check-out starts the cleaning task. A room is ready only after cleaning and inspection.', 'Books that balance by themselves' => 'Every charge, payment and refund posts to double-entry accounts as it happens.', 'Payroll with dated rules' => 'Income tax and social security follow the rules in force that month, and each payslip shows its working.', 'Several properties, one view' => 'Managers see their own guest house. Head office sees the group.'] as $h => $p)<div><h2 class="text-lg!">{{ $h }}</h2><p class="mt-1.5 text-muted">{{ $p }}</p></div>@endforeach
    </div></section>
    <section class="mx-auto max-w-6xl px-4 py-14"><h2 class="mb-6 text-2xl!">Plans</h2><div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ($plans as $p)<div class="card flex flex-col p-5"><h3 class="font-semibold">{{ $p->name }}</h3><p class="mt-1 text-sm text-muted">{{ $p->description }}</p><p class="mt-4"><span class="text-2xl font-semibold tabular-nums">${{ (float) ($p->prices['USD']['monthly'] ?? 0) }}</span> <span class="text-sm text-muted">a month</span></p><ul class="mb-5 mt-3 space-y-1 text-sm"><li>{{ $p->limits['rooms'] ? 'Up to '.$p->limits['rooms'].' rooms' : 'Unlimited rooms' }}</li><li>{{ $p->limits['users'] ? $p->limits['users'].' users' : 'Unlimited users' }}</li></ul><a class="btn mt-auto" href="{{ route('register', ['plan' => $p->code]) }}">Choose {{ $p->name }}</a></div>@endforeach
    </div></section>
</main>
<footer class="mx-auto max-w-6xl px-4 pb-10 text-sm text-muted">{{ config('erp.vendor') }}</footer>
</body></html>
