<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupportPriority;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $organisation_id
 * @property int $sla_policy_id
 * @property SupportPriority $priority
 * @property int $response_minutes
 * @property int $resolution_minutes
 */
class SlaTarget extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['priority' => SupportPriority::class, 'response_minutes' => 'integer', 'resolution_minutes' => 'integer'];
    }
}
