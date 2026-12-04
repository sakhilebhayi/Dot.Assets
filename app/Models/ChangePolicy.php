<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ChangeType;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * Who must approve a type of change, and how many of them: the approver set a change of that type goes to.
 *
 * @property int $id
 * @property int $organisation_id
 * @property ChangeType $type
 * @property int $approvals_required
 * @property list<string> $approver_roles
 */
class ChangePolicy extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['type' => ChangeType::class, 'approver_roles' => 'array'];
    }
}
