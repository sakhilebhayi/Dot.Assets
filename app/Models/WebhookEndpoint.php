<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** A place the platform tells when something happened (spec sections 30 and 32). The secret that signs every delivery is stored encrypted and shown once. */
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
