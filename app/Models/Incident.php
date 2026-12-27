<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IncidentStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A major incident (spec section 22): one event that many calls are about. It has a severity, a timeline, a log of what was told to whom, and a post-incident review
 * that has to be written before it can be closed.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property string $title
 * @property int $severity
 * @property IncidentStatus $status
 * @property string|null $summary
 * @property string|null $impact
 * @property int $declared_by
 * @property Carbon $declared_at
 * @property Carbon|null $mitigated_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $closed_at
 * @property string|null $review_summary
 * @property string|null $review_cause
 * @property string|null $review_went_well
 * @property string|null $review_improvements
 * @property Carbon|null $review_completed_at
 * @property int|null $review_completed_by
 */
class Incident extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'status' => IncidentStatus::class, 'severity' => 'integer', 'declared_at' => 'datetime', 'mitigated_at' => 'datetime', 'resolved_at' => 'datetime',
            'closed_at' => 'datetime', 'review_completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function declarer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declared_by');
    }

    /** @return HasMany<SupportCall, $this> */
    public function calls(): HasMany
    {
        return $this->hasMany(SupportCall::class);
    }

    /** @return HasMany<IncidentUpdate, $this> */
    public function updates(): HasMany
    {
        return $this->hasMany(IncidentUpdate::class);
    }
}
