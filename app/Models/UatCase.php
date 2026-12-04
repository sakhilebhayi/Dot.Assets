<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One test a release must pass before it goes live (spec section 25).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $release_id
 * @property int $number
 * @property string $title
 * @property string $steps
 * @property string $expected
 * @property bool $required
 * @property int|null $assigned_to
 */
class UatCase extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['required' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return BelongsTo<Release, $this> */
    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'release_id');
    }

    /** @return HasMany<UatExecution, $this> */
    public function executions(): HasMany
    {
        return $this->hasMany(UatExecution::class, 'uat_case_id');
    }
}
