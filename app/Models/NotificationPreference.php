<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One person's choices for one category of notice (spec section 32): which channels, an optional daily digest and quiet hours. */
class NotificationPreference extends Model
{
    public $timestamps = true;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['mail' => 'boolean', 'in_app' => 'boolean'];
    }
}
