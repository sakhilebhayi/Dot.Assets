<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The person an asset is in the care of. Not always someone who signs in, so it is its own record (a user_id is optional).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int|null $department_id
 * @property int|null $user_id
 * @property string $name
 * @property string|null $email
 * @property string|null $employee_number
 * @property Carbon|null $archived_at
 */
class Custodian extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'employee_number', 'department_id', 'user_id', 'archived_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime'];
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('archived_at'));
    }
}
