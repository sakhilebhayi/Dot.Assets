<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\Scopes\OrganisationScope;
use App\Models\Team;
use App\Support\CurrentOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Every register model carries organisation_id and is filtered by it. A new row takes the current organisation; a row made with no organisation, or
 * moved to another one, is refused. The one sanctioned bypass is scopeForOrganisation(), which names the organisation (tests/Feature/Access/ScopeGuardTest
 * fails if any other code removes the scope).
 */
trait BelongsToOrganisation
{
    public static function bootBelongsToOrganisation(): void
    {
        static::addGlobalScope(new OrganisationScope);

        static::creating(function ($model): void {
            $current = CurrentOrganisation::id();

            if ($model->organisation_id === null) {
                $model->organisation_id = $current;
            }

            if ($model->organisation_id === null) {
                throw new LogicException(class_basename($model).' cannot be created without an organisation.');
            }

            if ($current !== null && (int) $model->organisation_id !== $current) {
                throw new LogicException(class_basename($model).' cannot be created for another organisation.');
            }
        });

        static::updating(function ($model): void {
            if ($model->isDirty('organisation_id')) {
                throw new LogicException(class_basename($model).' cannot move to another organisation.');
            }
        });
    }

    /** @return BelongsTo<Team, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'organisation_id');
    }

    /**
     * The named, sanctioned bypass of the organisation scope: rows of exactly this organisation, whoever is signed in. For system code that works
     * on behalf of an organisation (the first-sign-in bootstrap, audit verification, imports).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeForOrganisation(Builder $query, int $organisationId): Builder
    {
        return $query->withoutGlobalScope(OrganisationScope::class)->where($this->qualifyColumn('organisation_id'), $organisationId);
    }
}
