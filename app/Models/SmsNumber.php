<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One person's mobile number for SMS, with the confirmation code that proves it is theirs. */
class SmsNumber extends Model
{
    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['confirmed_at' => 'datetime', 'code_expires_at' => 'datetime'];
    }
}
