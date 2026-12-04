<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A recorded sign that the service was alive at an instant (P9). */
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
