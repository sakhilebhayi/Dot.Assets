<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Scopes\OrganisationScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A row of the audit chain, for READING. It is filtered to the current organisation like the rest of the register. Rows are written only by
 * App\Services\Audit\AuditLog (which holds the chain's lock); the model refuses to save and the database refuses UPDATE and DELETE.
 *
 * @property int $id
 * @property int $chain
 * @property int $seq
 * @property int|null $organisation_id
 * @property int|null $actor_id
 * @property string $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string|null $before
 * @property string|null $after
 * @property string|null $reason
 * @property string $source
 * @property string|null $approval_status
 * @property string|null $request_id
 * @property string|null $ip_hash
 * @property string $created_at
 * @property string $prev_hash
 * @property string $hash
 */
class AuditEntry extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::addGlobalScope(new OrganisationScope);

        static::saving(function (): void {
            throw new LogicException('Audit entries are written by AuditLog only.');
        });
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return array<string, mixed> */
    public function afterValues(): array
    {
        return $this->after === null ? [] : (array) json_decode($this->after, true);
    }

    /** @return array<string, mixed> */
    public function beforeValues(): array
    {
        return $this->before === null ? [] : (array) json_decode($this->before, true);
    }
}
