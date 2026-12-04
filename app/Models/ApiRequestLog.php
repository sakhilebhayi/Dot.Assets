<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** One line per API request: who (token), what (method and path, no query string or body), the answer and how long it took. */
class ApiRequestLog extends Model
{
    use BelongsToOrganisation;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
