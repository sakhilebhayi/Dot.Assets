<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One entry of a major incident's communication log: what was said, by whom, to the team (`internal`) or to the people affected (`stakeholders`).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $incident_id
 * @property int $author_id
 * @property string $audience
 * @property string $body
 * @property Carbon $created_at
 */
class IncidentUpdate extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
