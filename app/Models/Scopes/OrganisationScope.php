<?php

declare(strict_types=1);

namespace App\Models\Scopes;

use App\Support\CurrentOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Fail-closed: no organisation means no rows (1 = 0), never "all rows". */
class OrganisationScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $organisation = CurrentOrganisation::id();

        if ($organisation === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('organisation_id'), $organisation);
    }
}
