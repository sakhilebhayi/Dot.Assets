<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A planned or unplanned period when the service was not available.
 *
 * @property int $id
 * @property string $kind
 * @property string $source
 * @property Carbon $started_at
 * @property Carbon|null $ended_at
 * @property string $summary
 * @property int|null $recorded_by
 */
class Outage extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
