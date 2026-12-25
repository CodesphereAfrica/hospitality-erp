<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Append-only, hash-chained audit trail. `php artisan audit:verify` recomputes the chain. */
class Audit
{
    public const HIDDEN = ['password', 'credentials', 'two_factor_secret', 'two_factor_recovery', 'id_number', 'national_id', 'bank_account_number', 'pin', 'pin_hash', 'token_hash', 'remember_token', 'qr_token', 'request', 'response'];

    public static function log(string $action, ?Model $subject = null, array $changes = [], ?string $note = null): void
    {
        $ctx = Tenancy::current();
        $tenantId = $ctx->check() ? $ctx->id() : ($subject?->getAttribute('tenant_id') ?? null);
        foreach (self::HIDDEN as $h) foreach ($changes as $k => $v) if (is_array($v) && array_key_exists($h, $v)) $changes[$k][$h] = '[hidden]';
        $row = [
            'tenant_id' => $tenantId,
            'user_id' => auth('web')->id(),
            'platform_admin_id' => auth('platform')->id(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'changes' => $changes ? json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
            'note' => $note,
            'ip' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),
            'created_at' => now()->toDateTimeString(),
        ];
        // After commit, so the audit chain never holds a lock while a booking or payment is still being decided.
        DB::afterCommit(fn () => DB::transaction(function () use ($row, $tenantId) {
            $key = $tenantId ?? 0;
            DB::table('audit_heads')->insertOrIgnore(['chain' => $key, 'hash' => str_repeat('0', 64)]);
            $prev = DB::table('audit_heads')->where('chain', $key)->lockForUpdate()->value('hash');
            $row['prev_hash'] = $prev;
            $row['hash'] = self::hash($row);
            DB::table('audit_logs')->insert($row);
            DB::table('audit_heads')->where('chain', $key)->update(['hash' => $row['hash']]);
        }, 5));
    }

    public static function hash(array $r): string
    {
        return hash_hmac('sha256', implode('|', array_map(fn ($k) => (string) ($r[$k] ?? ''), ['prev_hash', 'tenant_id', 'user_id', 'platform_admin_id', 'action', 'subject_type', 'subject_id', 'changes', 'note', 'created_at'])), (string) config('app.key'));
    }
}
