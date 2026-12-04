<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The size of the database and the private storage on one day, with the row count of every table. */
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
