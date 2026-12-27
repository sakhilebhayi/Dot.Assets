<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One attempt to deliver a notice on one channel, kept so a failure is seen. Never holds the text of a notice.
 *
 * @property int $id
 * @property int|null $organisation_id
 * @property int|null $user_id
 * @property string $type
 * @property string $channel
 * @property string $status
 * @property string|null $error
 * @property Carbon $created_at
 */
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
