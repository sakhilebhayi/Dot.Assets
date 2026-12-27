<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReleaseStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A bundle of approved changes that goes live together once its user tests pass (spec section 25). Three different people are involved: the release manager,
 * whoever signs the testing off, and whoever approves the deployment.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property string $name
 * @property string|null $version
 * @property string|null $description
 * @property ReleaseStatus $status
 * @property Carbon|null $planned_on
 * @property int $manager_id
 * @property int|null $uat_signed_off_by
 * @property Carbon|null $uat_signed_off_at
 * @property int|null $deployment_approved_by
 * @property Carbon|null $deployment_approved_at
 * @property Carbon|null $deployed_at
 * @property string|null $notes
 */
class Release extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['status' => ReleaseStatus::class, 'planned_on' => 'date:Y-m-d', 'uat_signed_off_at' => 'datetime', 'deployment_approved_at' => 'datetime', 'deployed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uatSigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uat_signed_off_by');
    }

    /** @return BelongsTo<User, $this> */
    public function deploymentApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deployment_approved_by');
    }

    /** @return HasMany<ChangeRequest, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(ChangeRequest::class, 'release_id');
    }

    /** @return HasMany<UatCase, $this> */
    public function cases(): HasMany
    {
        return $this->hasMany(UatCase::class, 'release_id');
    }

    /** @return HasMany<Defect, $this> */
    public function defects(): HasMany
    {
        return $this->hasMany(Defect::class, 'release_id');
    }
}
