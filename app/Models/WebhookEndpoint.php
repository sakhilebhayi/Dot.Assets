<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A place the platform tells when something happened (spec sections 30 and 32). The secret that signs every delivery is stored encrypted and shown once.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $name
 * @property string $url
 * @property string $secret
 * @property string|null $previous_secret
 * @property Carbon|null $previous_secret_expires_at
 * @property list<string> $events
 * @property bool $active
 * @property int $failures
 * @property string|null $disabled_reason
 * @property int $created_by
 * @property Carbon|null $last_delivery_at
 */
class WebhookEndpoint extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'previous_secret' => 'encrypted', 'events' => 'array', 'active' => 'boolean', 'previous_secret_expires_at' => 'datetime', 'last_delivery_at' => 'datetime'];
    }
}
