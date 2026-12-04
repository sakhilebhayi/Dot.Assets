<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ApprovalKind;
use App\Enums\ApprovalStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A change that waits for a second person. The payload holds exactly what will be applied (field => new value, or the target lifecycle state).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $asset_id
 * @property ApprovalKind $kind
 * @property array<string, mixed> $payload
 * @property string $reason
 * @property ApprovalStatus $status
 * @property int $proposed_by
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 */
class ApprovalRequest extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $fillable = ['asset_id', 'kind', 'payload', 'reason', 'status', 'proposed_by', 'decided_by', 'decided_at', 'decision_note'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['kind' => ApprovalKind::class, 'status' => ApprovalStatus::class, 'payload' => 'array', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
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

    public function isPending(): bool
    {
        return $this->status === ApprovalStatus::Pending;
    }
}
