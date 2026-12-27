<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Where a verification result disagrees with the register. Open until someone other than the verifier decides it (VerificationReview).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $project_id
 * @property int|null $record_id
 * @property int|null $asset_id
 * @property DiscrepancyType $type
 * @property array<string, mixed>|null $detail
 * @property DiscrepancyStatus $status
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property bool $register_changed
 */
class VerificationDiscrepancy extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'type' => DiscrepancyType::class,
            'status' => DiscrepancyStatus::class,
            'detail' => 'array',
            'decided_at' => 'datetime',
            'register_changed' => 'boolean',
        ];
    }

    /** @return BelongsTo<VerificationProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(VerificationProject::class, 'project_id');
    }

    /** @return BelongsTo<VerificationRecord, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(VerificationRecord::class, 'record_id');
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }
}
