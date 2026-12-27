<?php

declare(strict_types=1);

namespace App\Services\Condition;

use App\Enums\AssetCondition;
use App\Enums\AssetLifecycle;
use App\Enums\Permission;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\ConditionAssessment;
use App\Models\ConditionPhoto;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Media\CleanImage;
use App\Services\Media\MediaRefused;
use App\Services\Register\AssetChanges;
use App\Services\Register\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Condition management (spec section 17). An assessment is a dated, never-edited record: who looked, when, what they found, and a few photographs. The asset's
 * own condition and its `last_assessed_on` follow the NEWEST assessment (a late entry for an earlier date is kept in the history and changes nothing), and the
 * change to the asset goes through AssetChanges like any other. A drop of `deterioration_steps` or more grades on the scale (best to worst) is flagged.
 *
 * What is due is computed from policy: each category may set its own interval in months, otherwise the organisation's default applies; 0 means "not on a schedule".
 */
class Conditions
{
    public const MAX_PHOTOS = 4;

    public const DISK = 'local';

    public function __construct(
        private readonly AuditLog $audit,
        private readonly AssetChanges $changes,
        private readonly AccessResolver $access,
        private readonly Settings $settings,
        private readonly ConditionScale $scale,
        private readonly CleanImage $images,
    ) {}

    /**
     * @param  list<UploadedFile>  $photos
     *
     * @throws ConditionRefused
     */
    public function assess(User $actor, Asset $asset, AssetCondition $condition, ?string $notes = null, ?string $assessedOn = null, array $photos = [], string $source = 'web', ?string $grade = null): ConditionAssessment
    {
        $on = $this->date($assessedOn);

        if (count($photos) > self::MAX_PHOTOS) {
            throw new ConditionRefused('At most '.self::MAX_PHOTOS.' photographs can go with one assessment.');
        }

        if (! $this->scale->enabled($condition)) {
            throw new ConditionRefused('This organisation does not use that condition.');
        }

        // Photographs are checked first, so a bad one refuses the assessment before anything is written.
        $cleaned = [];

        foreach ($photos as $photo) {
            try {
                $cleaned[] = $this->images->fromUpload($photo);
            } catch (MediaRefused $e) {
                throw new ConditionRefused($e->getMessage());
            }
        }

        return DB::transaction(function () use ($actor, $asset, $condition, $notes, $on, $cleaned, $source, $grade): ConditionAssessment {
            $asset = Asset::query()->whereKey($asset->getKey())->lockForUpdate()->firstOrFail();

            if (! $this->access->canOn($actor, Permission::ConditionsAssess, $asset)) {
                throw new ConditionRefused('You do not have the right to assess this asset.');
            }

            if ($asset->isArchived() || $asset->pending_approval || $asset->lifecycle === AssetLifecycle::Disposed) {
                throw new ConditionRefused('The asset is archived, disposed of or not yet approved, so it cannot be assessed.');
            }

            $latest = $asset->last_assessed_on;
            $newest = $latest === null || $on->gte($latest);
            $previous = $asset->condition;
            $steps = $this->settings->current()->deterioration_steps;
            $deteriorated = $steps > 0 && ($condition->rank() - $previous->rank()) >= $steps;

            $assessment = ConditionAssessment::query()->create([
                'asset_id' => $asset->getKey(), 'condition' => $condition, 'previous_condition' => $previous, 'notes' => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null,
                'assessed_by' => $actor->getKey(), 'assessed_on' => $on->toDateString(), 'deteriorated' => $deteriorated && $newest, 'grade' => $grade,
            ]);

            if ($newest) {
                if ($condition !== $previous) {
                    $this->changes->apply($asset, ['condition' => $condition], $actor, 'assessment:'.$assessment->getKey(), $assessment->notes ?? 'Condition assessed', null, null, 'asset.condition_assessed');
                }

                Asset::query()->whereKey($asset->getKey())->toBase()->update(['last_assessed_on' => $on->toDateString()]);
            }

            foreach ($cleaned as $bytes) {
                $sha = hash('sha256', $bytes);
                $path = "condition/{$asset->organisation_id}/{$assessment->getKey()}-".substr($sha, 0, 24).'.jpg';
                Storage::disk(self::DISK)->put($path, $bytes);
                ConditionPhoto::query()->firstOrCreate(['assessment_id' => $assessment->getKey(), 'sha256' => $sha], ['path' => $path, 'mime' => 'image/jpeg', 'size_bytes' => strlen($bytes), 'uploaded_by' => $actor->getKey()]);
            }

            $this->audit->record('condition.assessed', [
                'subject' => $assessment, 'actor' => $actor, 'source' => $source, 'reason' => $assessment->notes,
                'after' => ['asset_id' => $asset->getKey(), 'condition' => $condition->value, 'previous' => $previous->value, 'assessed_on' => $on->toDateString(), 'deteriorated' => $assessment->deteriorated, 'applied_to_asset' => $newest] + ($grade !== null ? ['grade' => $grade] : []),
            ]);

            return $assessment;
        });
    }

    public function photoContents(ConditionPhoto $photo): ?string
    {
        return Storage::disk(self::DISK)->get($photo->path);
    }

    /**
     * Assets that are due for an assessment today: never assessed, or last assessed longer ago than their interval. Disposed, retired, archived and
     * unapproved assets are never due, and neither is an asset whose interval is 0.
     *
     * @return Builder<Asset>
     */
    public function due(?Carbon $today = null, ?User $for = null): Builder
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $default = $this->settings->current()->default_assessment_months;
        $own = AssetCategory::query()->whereNotNull('assessment_interval_months')->get(['id', 'assessment_interval_months']);
        $ownIds = $own->pluck('id')->all();

        $query = Asset::query()->notArchived()->where('assets.pending_approval', false)->whereNotIn('assets.lifecycle', [AssetLifecycle::Retired->value, AssetLifecycle::Disposed->value, AssetLifecycle::Planned->value]);

        if ($for !== null) {
            $this->access->limitAssets($query, $for, Permission::ConditionsView);
        }

        $cutoff = fn (int $months) => fn (Builder $q) => $q->whereNull('assets.last_assessed_on')->orWhere('assets.last_assessed_on', '<=', $today->copy()->subMonths($months)->toDateString());

        return $query->where(function (Builder $outer) use ($own, $ownIds, $default, $cutoff): void {
            $outer->whereRaw('1 = 0');

            foreach ($own->where('assessment_interval_months', '>', 0)->groupBy('assessment_interval_months') as $months => $categories) {
                $outer->orWhere(fn (Builder $q) => $q->whereIn('assets.category_id', $categories->pluck('id')->all())->where($cutoff((int) $months)));
            }

            if ($default > 0) {
                $outer->orWhere(fn (Builder $q) => $q->where(fn (Builder $c) => $c->whereNull('assets.category_id')->orWhereNotIn('assets.category_id', $ownIds))->where($cutoff($default)));
            }
        });
    }

    /** When an asset is next due, from its last assessment and its interval; null when it is not on a schedule or has never been assessed (it is due now). */
    public function nextDue(Asset $asset): ?Carbon
    {
        $months = $asset->category->assessment_interval_months ?? $this->settings->current()->default_assessment_months;

        return $months > 0 && $asset->last_assessed_on !== null ? $asset->last_assessed_on->copy()->addMonths($months) : null;
    }

    /**
     * Assets whose newest assessment was a deterioration.
     *
     * @return Builder<ConditionAssessment>
     */
    public function deteriorated(?User $for = null): Builder
    {
        $visible = Asset::query()->notArchived();

        if ($for !== null) {
            $this->access->limitAssets($visible, $for, Permission::ConditionsView);
        }

        // The latest assessment of its asset (nothing dated later, and on the same day nothing made later), and a drop.
        return ConditionAssessment::query()->where('condition_assessments.deteriorated', true)
            ->whereIn('condition_assessments.asset_id', $visible->select('assets.id'))
            ->whereNotExists(function ($newer): void {
                $newer->selectRaw('1')->from('condition_assessments as c2')->whereColumn('c2.asset_id', 'condition_assessments.asset_id')
                    ->where(fn ($w) => $w->whereColumn('c2.assessed_on', '>', 'condition_assessments.assessed_on')
                        ->orWhere(fn ($same) => $same->whereColumn('c2.assessed_on', 'condition_assessments.assessed_on')->whereColumn('c2.id', '>', 'condition_assessments.id')));
            });
    }

    /**
     * @return array{by_condition: array<string, int>, due: int, never: int, deteriorated: int, total: int}
     */
    public function summary(?Carbon $today = null, ?User $for = null): array
    {
        $live = Asset::query()->notArchived()->where('assets.pending_approval', false)->where('assets.lifecycle', '<>', AssetLifecycle::Disposed->value);

        if ($for !== null) {
            $this->access->limitAssets($live, $for, Permission::ConditionsView);
        }

        $counts = (clone $live)->selectRaw('assets.condition as c, count(*) as n')->groupBy('assets.condition')->toBase()->pluck('n', 'c')->all();
        $byCondition = [];

        foreach (AssetCondition::cases() as $condition) {
            $byCondition[$condition->value] = (int) ($counts[$condition->value] ?? 0);
        }

        return [
            'by_condition' => $byCondition, 'due' => $this->due($today, $for)->count(), 'never' => (clone $live)->whereNull('assets.last_assessed_on')->count(),
            'deteriorated' => $this->deteriorated($for)->count(), 'total' => array_sum($byCondition),
        ];
    }

    private function date(?string $value): Carbon
    {
        if ($value === null || $value === '') {
            return Carbon::today();
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            throw new ConditionRefused('The date is not a date.');
        }

        if ($date->isFuture()) {
            throw new ConditionRefused('An assessment cannot be dated in the future.');
        }

        return $date;
    }
}
