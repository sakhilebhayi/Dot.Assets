<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VerificationStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What is being verified, when, and by whom. The scope is a department, a cost centre and/or a location (a location takes everything inside it); a
 * project with none of them covers the whole register. Progress is always counted from the records, never stored.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $name
 * @property string|null $description
 * @property VerificationStatus $status
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property int|null $department_id
 * @property int|null $cost_centre_id
 * @property int|null $location_id
 * @property int $created_by
 * @property int|null $activated_by
 * @property Carbon|null $activated_at
 * @property int|null $closed_by
 * @property Carbon|null $closed_at
 * @property int|null $reviewed_by
 * @property Carbon|null $reviewed_at
 * @property string|null $review_note
 * @property int|null $expected_count
 */
class VerificationProject extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'status' => VerificationStatus::class,
            'period_start' => 'date',
            'period_end' => 'date',
            'activated_at' => 'datetime',
            'closed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<CostCentre, $this> */
    public function costCentre(): BelongsTo
    {
        return $this->belongsTo(CostCentre::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function verifiers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'verification_project_verifiers', 'project_id', 'user_id')->withTimestamps();
    }

    /** @return HasMany<VerificationRecord, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(VerificationRecord::class, 'project_id');
    }

    /** @return HasMany<VerificationDiscrepancy, $this> */
    public function discrepancies(): HasMany
    {
        return $this->hasMany(VerificationDiscrepancy::class, 'project_id');
    }

    public function isActive(): bool
    {
        return $this->status === VerificationStatus::Active;
    }

    public function isReviewed(): bool
    {
        return $this->reviewed_at !== null;
    }
}
