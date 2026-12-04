<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A failed sign-in, a refusal or a revoked session, for the security log. */
class SecurityEvent extends Model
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
