<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ChangeOutcome;
use App\Enums\ChangeStatus;
use App\Enums\ChangeType;
use App\Models\Concerns\BelongsToOrganisation;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A request to change something in the service (spec section 24): what, why, how risky, how to undo it, when, and who approved it.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property string $title
 * @property string $description
 * @property ChangeType $type
 * @property ChangeStatus $status
 * @property int $risk
 * @property int $impact
 * @property string|null $risk_assessment
 * @property string|null $impact_assessment
 * @property string|null $backout_plan
 * @property string|null $test_plan
 * @property CarbonInterface|null $window_start
 * @property CarbonInterface|null $window_end
 * @property int $requester_id
 * @property int|null $implementer_id
 * @property int|null $release_id
 * @property int $approvals_required
 * @property int $approval_round
 * @property Carbon|null $submitted_at
 * @property Carbon|null $approved_at
 * @property Carbon|null $started_at
 * @property Carbon|null $implemented_at
 * @property ChangeOutcome|null $outcome
 * @property string|null $review_notes
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $closed_at
 */
class ChangeRequest extends Model
{
    use BelongsToOrganisation;

    /** The words for 1 to 3 on the risk and impact scales. */
    public const LEVELS = [1 => 'Low', 2 => 'Medium', 3 => 'High'];

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'type' => ChangeType::class, 'status' => ChangeStatus::class, 'outcome' => ChangeOutcome::class,
            'window_start' => 'datetime', 'window_end' => 'datetime', 'submitted_at' => 'datetime', 'approved_at' => 'datetime', 'started_at' => 'datetime',
            'implemented_at' => 'datetime', 'reviewed_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /** @return BelongsTo<User, $this> */
    public function implementer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'implementer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return BelongsTo<Release, $this> */
    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'release_id');
    }

    /** @return BelongsToMany<Asset, $this> */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'change_assets', 'change_request_id', 'asset_id');
    }

    /** @return BelongsToMany<SupportCall, $this> */
    public function calls(): BelongsToMany
    {
        return $this->belongsToMany(SupportCall::class, 'change_calls', 'change_request_id', 'support_call_id');
    }

    /** @return BelongsToMany<Problem, $this> */
    public function problems(): BelongsToMany
    {
        return $this->belongsToMany(Problem::class, 'change_problems', 'change_request_id', 'problem_id');
    }

    /** @return HasMany<ChangeApproval, $this> */
    public function approvals(): HasMany
    {
        return $this->hasMany(ChangeApproval::class, 'change_request_id');
    }
}
