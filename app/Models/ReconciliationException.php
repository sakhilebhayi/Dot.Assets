<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExceptionStatus;
use App\Enums\ReconClass;
use App\Enums\ResolutionKind;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One difference a run found, as a trackable case (spec section 12: "Exception #EX-000123"). Resolved by a proposal one person makes and another decides.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $run_id
 * @property int $number
 * @property ReconClass $class
 * @property ExceptionStatus $status
 * @property int|null $asset_id
 * @property int|null $financial_line_id
 * @property string $asset_number
 * @property string|null $match_layer
 * @property int|null $confidence
 * @property int|null $register_cents
 * @property int|null $finance_cents
 * @property int|null $difference_cents
 * @property array<string, mixed>|null $detail
 * @property bool $is_addition
 * @property int|null $owner_id
 * @property Carbon|null $due_on
 * @property ResolutionKind|null $resolution
 * @property array<string, mixed>|null $proposal
 * @property string|null $proposal_reason
 * @property int|null $proposed_by
 * @property Carbon|null $proposed_at
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property bool $register_changed
 * @property Carbon $created_at
 */
class ReconciliationException extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'class' => ReconClass::class, 'status' => ExceptionStatus::class, 'resolution' => ResolutionKind::class, 'detail' => 'array', 'proposal' => 'array',
            'is_addition' => 'boolean', 'register_changed' => 'boolean', 'due_on' => 'date', 'proposed_at' => 'datetime', 'decided_at' => 'datetime',
        ];
    }

    public function reference(): string
    {
        return 'EX-'.str_pad((string) $this->number, 6, '0', STR_PAD_LEFT);
    }

    /** @return BelongsTo<ReconciliationRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(ReconciliationRun::class, 'run_id');
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Days since the case was raised (aging). */
    public function ageDays(): int
    {
        return (int) $this->created_at->startOfDay()->diffInDays(now()->startOfDay(), true);
    }

    public function isOverdue(): bool
    {
        return $this->status->isActive() && $this->due_on !== null && $this->due_on->isPast() && ! $this->due_on->isToday();
    }
}
