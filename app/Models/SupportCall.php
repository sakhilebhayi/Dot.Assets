<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupportCategory;
use App\Enums\SupportKind;
use App\Enums\SupportPriority;
use App\Enums\SupportStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One support call (spec sections 18 to 22). The reference never changes, through escalation or reopening. The four `*_at` instants of the service levels are
 * stored (see App\Services\Support\Sla) so that "overdue" is a comparison with the clock, in SQL as well as in code.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property SupportKind $kind
 * @property SupportCategory $category
 * @property string $title
 * @property string $description
 * @property int $requester_id
 * @property int|null $department_id
 * @property int|null $location_id
 * @property int $impact
 * @property int $urgency
 * @property SupportPriority $priority
 * @property SupportStatus $status
 * @property int $line
 * @property int|null $assigned_to
 * @property int|null $problem_id
 * @property int|null $incident_id
 * @property int|null $sla_policy_id
 * @property CarbonInterface|null $response_due_at
 * @property CarbonInterface|null $response_warn_at
 * @property CarbonInterface|null $resolution_due_at
 * @property CarbonInterface|null $resolution_warn_at
 * @property CarbonInterface|null $responded_at
 * @property CarbonInterface|null $resolved_at
 * @property CarbonInterface|null $closed_at
 * @property CarbonInterface|null $cancelled_at
 * @property CarbonInterface|null $sla_paused_at
 * @property CarbonInterface|null $response_warned_at
 * @property CarbonInterface|null $response_breached_at
 * @property CarbonInterface|null $resolution_warned_at
 * @property CarbonInterface|null $resolution_breached_at
 * @property int $escalation_count
 * @property int|null $satisfaction
 * @property string|null $satisfaction_comment
 * @property Carbon|null $satisfaction_at
 * @property CarbonInterface|null $escalated_at
 * @property int $reopen_count
 * @property string|null $resolution
 * @property string|null $root_cause
 * @property Carbon $created_at
 */
class SupportCall extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'kind' => SupportKind::class,
            'category' => SupportCategory::class,
            'priority' => SupportPriority::class,
            'status' => SupportStatus::class,
            'impact' => 'integer',
            'urgency' => 'integer',
            'line' => 'integer',
            'escalation_count' => 'integer', 'satisfaction_at' => 'datetime',
            'reopen_count' => 'integer',
            'response_due_at' => 'datetime',
            'response_warn_at' => 'datetime',
            'resolution_due_at' => 'datetime',
            'resolution_warn_at' => 'datetime',
            'responded_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'sla_paused_at' => 'datetime',
            'response_warned_at' => 'datetime',
            'response_breached_at' => 'datetime',
            'resolution_warned_at' => 'datetime',
            'resolution_breached_at' => 'datetime',
            'escalated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<Problem, $this> */
    public function problem(): BelongsTo
    {
        return $this->belongsTo(Problem::class);
    }

    /** @return BelongsTo<Incident, $this> */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /** @return BelongsTo<SlaPolicy, $this> */
    public function policy(): BelongsTo
    {
        return $this->belongsTo(SlaPolicy::class, 'sla_policy_id');
    }

    /** @return BelongsToMany<Asset, $this> */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class, 'support_call_assets', 'support_call_id', 'asset_id');
    }

    /** @return HasMany<SupportCallEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SupportCallEvent::class);
    }
}
