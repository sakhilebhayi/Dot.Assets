<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line per API request: who (token), what (method and path, no query string or body), the answer and how long it took.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int|null $token_id
 * @property int|null $user_id
 * @property string $method
 * @property string $path
 * @property int $status
 * @property int $duration_ms
 * @property Carbon $created_at
 */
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
