<x-layouts.plain :title="'Join '.$tenant->display_name"><form method="post" class="space-y-4">@csrf
    <p class="text-sm text-muted">You are invited as <b>{{ $invitation->role->name }}</b> with {{ $invitation->email }}.</p>
    @if ($exists)<x-field name="password" label="Your current password" type="password" required />
    @else<x-field name="name" label="Your name" required /><x-field name="password" label="Choose a password" type="password" required autocomplete="new-password" help="At least 10 characters, with letters and numbers." /><x-field name="password_confirmation" label="Repeat password" type="password" required autocomplete="new-password" />@endif
    <button class="btn btn-primary w-full">Accept and sign in</button></form></x-layouts.plain>
