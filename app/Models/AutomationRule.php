<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One automation rule: a check from the fixed catalogue (App\Services\Automation\AutomationCatalogue), switched on or off, with the number that decides when it speaks.
 * A rule holds no code and no query: only a key, a threshold and one optional number.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $check_key
 * @property bool $active
 * @property int $threshold
 * @property int|null $param
 * @property int $failures
 * @property int|null $enabled_by
 * @property string|null $last_period
 * @property Carbon|null $last_run_at
 */
class AutomationRule extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['active' => 'boolean', 'last_run_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function enabler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enabled_by');
    }

    /** @return HasMany<AutomationRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class, 'rule_id')->orderByDesc('id');
    }
}
