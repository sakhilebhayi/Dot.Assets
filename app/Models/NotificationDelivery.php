<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One attempt to deliver a notice on one channel, kept so a failure is seen. Never holds the text of a notice. */
class NotificationDelivery extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
