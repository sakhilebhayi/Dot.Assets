<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssetCondition;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One dated assessment of an asset's condition. Never edited: the next one is the correction.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $asset_id
 * @property AssetCondition $condition
 * @property AssetCondition|null $previous_condition
 * @property string|null $notes
 * @property int $assessed_by
 * @property Carbon $assessed_on
 * @property bool $deteriorated
 */
class ConditionAssessment extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['condition' => AssetCondition::class, 'previous_condition' => AssetCondition::class, 'assessed_on' => 'date:Y-m-d', 'deteriorated' => 'boolean'];
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessed_by');
    }

    /** @return HasMany<ConditionPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ConditionPhoto::class, 'assessment_id');
    }
}
