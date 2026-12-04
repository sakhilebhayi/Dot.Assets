<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One field of one asset changing: who, what, previous, new, when, source, reason, approval. Append-only (database triggers). Written only by
 * App\Services\Register\AssetChanges.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $asset_id
 * @property int $user_id
 * @property string $field
 * @property string|null $previous_value
 * @property string|null $new_value
 * @property string $source
 * @property string|null $reason
 * @property string|null $approval_status
 * @property int|null $approval_request_id
 * @property int|null $audit_entry_id
 * @property Carbon $created_at
 */
class AssetChange extends Model
{
    use BelongsToOrganisation;

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['asset_id', 'user_id', 'field', 'previous_value', 'new_value', 'source', 'reason', 'approval_status', 'approval_request_id', 'audit_entry_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
