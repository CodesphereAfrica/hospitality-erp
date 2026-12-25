<x-layouts.plain :title="$platform ? 'Administrator sign-in' : 'Sign in'" :org="$org ?? null">
    <form method="post" action="{{ url()->current() }}" class="space-y-4" autocomplete="on">@csrf
        <x-field name="email" label="Email" type="email" required :autofocus="! old('email')" autocomplete="username" autocapitalize="none" spellcheck="false" />
        <x-field name="password" label="Password" type="password" required :autofocus="(bool) old('email')" autocomplete="current-password" />
        <div class="flex flex-wrap items-center justify-between gap-2">@unless ($platform)<x-field name="remember" label="Remember me on this device" type="bool" /><a class="link text-sm" href="{{ route('password.request') }}">Forgot password?</a>@endunless</div>
        <button class="btn btn-primary w-full">Sign in</button>
    </form>
    @unless ($platform)<p class="mt-5 text-center text-sm text-muted">New here? <a class="link" href="{{ route('register') }}">Create an account</a></p>@endunless
</x-layouts.plain>
