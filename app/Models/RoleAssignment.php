<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Role;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One role given to one person in one organisation, optionally narrowed to a department or a cost centre.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $user_id
 * @property Role $role
 * @property int|null $department_id
 * @property int|null $cost_centre_id
 * @property int|null $assigned_by
 */
class RoleAssignment extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $fillable = ['user_id', 'role', 'department_id', 'cost_centre_id', 'assigned_by'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['role' => Role::class];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
}
