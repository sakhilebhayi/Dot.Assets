<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupportPriority;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A service level (spec section 20): response and resolution targets per priority, the share of calls that must meet them, and when a warning is raised.
 * Nothing about it is fixed in code; the defaults are only what a new organisation starts with (App\Services\Support\SupportDefaults).
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $name
 * @property bool $is_default
 * @property bool $for_executives
 * @property bool $continuous
 * @property int $achievement_percent
 * @property int $warning_percent
 */
class SlaPolicy extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'for_executives' => 'boolean', 'continuous' => 'boolean', 'achievement_percent' => 'integer', 'warning_percent' => 'integer'];
    }

    /** @return HasMany<SlaTarget, $this> */
    public function targets(): HasMany
    {
        return $this->hasMany(SlaTarget::class);
    }

    public function target(SupportPriority $priority): ?SlaTarget
    {
        return $this->targets->firstWhere('priority', $priority);
    }
}
