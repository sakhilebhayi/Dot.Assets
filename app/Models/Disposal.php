<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DisposalMethod;
use App\Enums\DisposalStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The disposal of one asset (spec section 6): requested, approved by the asset side and (when the organisation asks for it) by finance, then completed, which
 * moves the asset to Disposed. A write-off made by a reconciliation case is a completed disposal of method write_off that points at the case.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property int $asset_id
 * @property int|null $open_asset_id
 * @property DisposalStatus $status
 * @property DisposalMethod $method
 * @property string $reason
 * @property Carbon $disposal_on
 * @property int $proceeds_cents
 * @property string|null $recipient
 * @property bool $write_off
 * @property int|null $carrying_value_cents
 * @property int|null $gain_loss_cents
 * @property int $requested_by
 * @property int|null $asset_decided_by
 * @property Carbon|null $asset_decided_at
 * @property string|null $asset_decision_note
 * @property int|null $finance_decided_by
 * @property Carbon|null $finance_decided_at
 * @property string|null $finance_decision_note
 * @property int|null $completed_by
 * @property Carbon|null $completed_at
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 * @property string|null $close_note
 * @property int|null $exception_id
 */
class Disposal extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'status' => DisposalStatus::class,
            'method' => DisposalMethod::class,
            'disposal_on' => 'date:Y-m-d',
            'write_off' => 'boolean',
            'asset_decided_at' => 'datetime',
            'finance_decided_at' => 'datetime',
            'completed_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function assetDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asset_decided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function financeDecider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finance_decided_by');
    }

    /** @return BelongsTo<User, $this> */
    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    /** @return BelongsTo<ReconciliationException, $this> */
    public function exception(): BelongsTo
    {
        return $this->belongsTo(ReconciliationException::class, 'exception_id');
    }
}
