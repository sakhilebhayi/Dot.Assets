<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupportEventKind;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a call's history. Written once and never changed; `visibility` is `internal` for notes the requester must not see.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $support_call_id
 * @property int|null $actor_id
 * @property SupportEventKind $kind
 * @property string $visibility
 * @property string|null $body
 * @property array<string, mixed>|null $data
 * @property Carbon $created_at
 */
class SupportCallEvent extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['kind' => SupportEventKind::class, 'data' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function isInternal(): bool
    {
        return $this->visibility === 'internal';
    }
}
