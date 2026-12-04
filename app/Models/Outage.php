<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A planned or unplanned period when the service was not available. */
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
