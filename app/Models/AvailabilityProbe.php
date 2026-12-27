<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A recorded sign that the service was alive at an instant (P9).
 *
 * @property int $id
 * @property Carbon $recorded_at
 * @property bool $ok
 * @property int $latency_ms
 * @property string $source
 */
class AvailabilityProbe extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['recorded_at' => 'datetime', 'ok' => 'boolean'];
    }
}
