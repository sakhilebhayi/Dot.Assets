<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One person's mobile number for SMS, with the confirmation code that proves it is theirs.
 *
 * @property int $id
 * @property int $user_id
 * @property string $number
 * @property string|null $code_hash
 * @property Carbon|null $code_expires_at
 * @property int $code_attempts
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $updated_at
 */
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
