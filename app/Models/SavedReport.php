<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The choices a person made in the report builder: which catalogue report, columns, filters, sort and grouping. Never SQL; the spec is validated against
 * the report's whitelist every time it is run, so a stored spec that no longer fits (a column was renamed) is refused, not trusted.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $user_id
 * @property string $name
 * @property string $report_key
 * @property array<string, mixed> $spec
 * @property bool $shared
 * @property Carbon $created_at
 */
class SavedReport extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['spec' => 'array', 'shared' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<ReportSchedule, $this> */
    public function schedules(): HasMany
    {
        return $this->hasMany(ReportSchedule::class);
    }
}
