<?php

namespace App\Models;

use App\Support\Audit;
use App\Support\Tenancy;
use App\Support\TenantScope;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Base of every tenant-owned record: scoped on read, stamped on create, locked to its tenant on update. */
abstract class TenantModel extends Model
{
    public const PROPERTY_COLUMN = null;
    public const AUDITED = false;

    protected $guarded = ['id', 'tenant_id'];

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (self $m) {
            $ctx = Tenancy::current();
            if ($ctx->bypassed() && $m->tenant_id) return;
            if ($m->tenant_id && (int) $m->tenant_id !== $ctx->id()) throw new LogicException('Record belongs to another tenant.');
            $m->tenant_id = $ctx->id();
        });
        static::updating(function (self $m) {
            if ($m->isDirty('tenant_id')) throw new LogicException('A record cannot change tenant.');
        });
        // Pick up database defaults, so a new record looks the same as one read back.
        static::created(function (self $m) {
            $row = $m->newQueryWithoutScopes()->toBase()->where($m->getKeyName(), $m->getKey())->first();
            if ($row) $m->setRawAttributes((array) $row);
        });
        if (static::AUDITED) {
            static::created(fn (self $m) => Audit::log('created', $m, ['after' => $m->getAttributes()]));
            static::updated(function (self $m) {
                $after = array_diff_key($m->getChanges(), ['updated_at' => 1]);
                if ($after) Audit::log('updated', $m, ['before' => array_intersect_key($m->getRawOriginal(), $after), 'after' => $after]);
            });
            static::deleted(fn (self $m) => Audit::log('deleted', $m, ['before' => $m->getAttributes()]));
        }
    }
}
