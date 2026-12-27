<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The size of the database and the private storage on one day, with the row count of every table.
 *
 * @property int $id
 * @property Carbon $taken_on
 * @property int $db_bytes
 * @property int $wal_bytes
 * @property int $storage_bytes
 * @property array<string, int> $tables
 */
class CapacitySnapshot extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['taken_on' => 'date:Y-m-d', 'tables' => 'array'];
    }
}
