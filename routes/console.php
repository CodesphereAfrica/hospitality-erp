<?php

use App\Console\Tasks;
use App\Models\BackupRun;
use App\Models\PlatformAdmin;
use App\Services\BackupService;
use App\Services\SubscriptionService;
use App\Support\Audit;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('erp:minute', fn () => app(Tasks::class)->everyMinute())->purpose('Expire holds, send messages, verify payments, retry fiscal submissions');
Artisan::command('erp:hourly', fn () => app(Tasks::class)->hourly())->purpose('Night audit and reminders for each property at its own local time');
Artisan::command('erp:subscriptions', fn () => app(SubscriptionService::class)->tick())->purpose('Subscription renewals, reminders and grace periods');

Artisan::command('erp:backup', function () {
    $b = app(BackupService::class)->run();
    $this->line("{$b->status}: {$b->path} ({$b->bytes} bytes)".($b->error ? " {$b->error}" : ''));
    return $b->status === 'ok' && $b->verified_at ? 0 : 1;
})->purpose('Create an encrypted, verified backup');

Artisan::command('erp:restore {file : Path to the .erpbak file} {database : Empty database to load into} {--files= : Folder to restore uploaded files into}', function () {
    app(BackupService::class)->restore($this->argument('file'), $this->argument('database'), $this->option('files'));
    $this->info('Restored. Point DB_DATABASE at it once you have checked it.');
})->purpose('Restore a backup into an empty database');

Artisan::command('erp:admin {email} {name}', function () {
    $pw = $this->secret('Password (at least 12 characters)');
    if (strlen((string) $pw) < 12) { $this->error('Too short.'); return 1; }
    PlatformAdmin::updateOrCreate(['email' => strtolower($this->argument('email'))], ['name' => $this->argument('name'), 'password' => $pw, 'is_active' => true]);
    $this->info('Platform administrator saved.');
})->purpose('Create or reset a CodeSphere Africa administrator');

Artisan::command('audit:verify', function () {
    $prev = [];
    $bad = 0;
    foreach (DB::table('audit_logs')->orderBy('id')->lazy(1000) as $r) {
        $r = (array) $r;
        $c = $r['tenant_id'] ?? 0;
        if ($r['prev_hash'] !== ($prev[$c] ?? str_repeat('0', 64)) || ! hash_equals(Audit::hash($r), $r['hash'])) { $bad++; $this->error("Broken at audit row {$r['id']}"); }
        $prev[$c] = $r['hash'];
    }
    foreach (DB::table('audit_heads')->get() as $h) if (($prev[$h->chain] ?? str_repeat('0', 64)) !== $h->hash) { $bad++; $this->error("Rows missing at the end of chain {$h->chain}"); }
    if (! $bad) $this->info('Audit trail intact.');
    return $bad ? 1 : 0;
})->purpose('Check the audit trail has not been altered');

Schedule::command('erp:minute')->everyMinute()->withoutOverlapping(10);
Schedule::command('erp:hourly')->hourly()->withoutOverlapping(120);
Schedule::command('erp:subscriptions')->hourlyAt(10)->withoutOverlapping(60);
Schedule::command('erp:backup')->dailyAt('01:30')->withoutOverlapping();
Schedule::command('audit:verify')->dailyAt('03:00');
Schedule::command('queue:prune-failed --hours=720')->daily();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
