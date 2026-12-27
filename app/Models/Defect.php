<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DefectStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A fault found while testing a release, optionally linked to the support call that reports it.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $release_id
 * @property int|null $uat_execution_id
 * @property int|null $support_call_id
 * @property string $title
 * @property string|null $description
 * @property int $severity
 * @property DefectStatus $status
 * @property int $reported_by
 * @property Carbon|null $closed_at
 */
class Defect extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['status' => DefectStatus::class, 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    /** @return BelongsTo<SupportCall, $this> */
    public function call(): BelongsTo
    {
        return $this->belongsTo(SupportCall::class, 'support_call_id');
    }

    /** @return BelongsTo<Release, $this> */
    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'release_id');
    }
}
