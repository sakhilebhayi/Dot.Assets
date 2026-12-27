<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A failed sign-in, a refusal or a revoked session, for the security log.
 *
 * @property int $id
 * @property int|null $organisation_id
 * @property int|null $user_id
 * @property string $kind
 * @property string|null $detail
 * @property string|null $ip_hash
 * @property Carbon $created_at
 */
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
