<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AssetCondition;
use App\Enums\VerificationOutcome;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One scan result. Written once by VerificationSync; the only later change is `is_current` going false when the same asset is scanned again.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $project_id
 * @property int|null $asset_id
 * @property string $scanned_code
 * @property VerificationOutcome $outcome
 * @property bool $is_current
 * @property int|null $location_id
 * @property AssetCondition|null $observed_condition
 * @property bool|null $custodian_confirmed
 * @property int|null $observed_custodian_id
 * @property string|null $notes
 * @property int $verified_by
 * @property Carbon $verified_at
 * @property Carbon $received_at
 * @property string $device_id
 * @property string $idempotency_key
 * @property array<string, mixed>|null $expected
 */
class VerificationRecord extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'outcome' => VerificationOutcome::class,
            'observed_condition' => AssetCondition::class,
            'is_current' => 'boolean',
            'custodian_confirmed' => 'boolean',
            'verified_at' => 'datetime',
            'received_at' => 'datetime',
            'expected' => 'array',
        ];
    }

    /** @return BelongsTo<VerificationProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(VerificationProject::class, 'project_id');
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return BelongsTo<User, $this> */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return HasMany<VerificationPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(VerificationPhoto::class, 'record_id');
    }

    /** @return HasMany<VerificationDiscrepancy, $this> */
    public function discrepancies(): HasMany
    {
        return $this->hasMany(VerificationDiscrepancy::class, 'record_id');
    }
}
