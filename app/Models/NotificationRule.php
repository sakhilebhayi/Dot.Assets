<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * An organisation's override of a notice's default channels.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $type
 * @property bool $in_app
 * @property bool $mail
 */
class NotificationRule extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['mail' => 'boolean', 'in_app' => 'boolean'];
    }
}
