<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $ctx = Tenancy::current();
        if ($ctx->bypassed()) return;
        $builder->where($model->qualifyColumn('tenant_id'), $ctx->id());
        if (($ids = $ctx->propertyIds()) !== null && $model::PROPERTY_COLUMN) {
            $col = $model->qualifyColumn($model::PROPERTY_COLUMN);
            $builder->where(fn ($q) => $q->whereIn($col, $ids)->when($model::PROPERTY_COLUMN !== 'id', fn ($q) => $q->orWhereNull($col)));
        }
    }
}
