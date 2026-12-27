<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person's choices for one category of notice (spec section 32): which channels, an optional daily digest and quiet hours.
 *
 * @property int $id
 * @property int $user_id
 * @property string $category
 * @property bool $mail
 * @property bool $in_app
 * @property string $digest
 * @property string|null $quiet_from
 * @property string|null $quiet_until
 */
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
