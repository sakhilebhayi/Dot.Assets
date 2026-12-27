<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ProblemStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The cause behind one or more incidents (spec section 23). A known error is a problem whose cause is understood and which has a workaround, so the desk
 * can give the workaround to every new call about it.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property string $title
 * @property string $statement
 * @property string|null $impact
 * @property ProblemStatus $status
 * @property string|null $root_cause
 * @property string|null $workaround
 * @property string|null $permanent_fix
 * @property string|null $preventative_action
 * @property string|null $resolution
 * @property Carbon|null $known_error_at
 * @property int|null $owner_id
 * @property int $created_by
 * @property Carbon|null $resolved_at
 * @property Carbon|null $closed_at
 */
class Problem extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['status' => ProblemStatus::class, 'known_error_at' => 'datetime', 'resolved_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<SupportCall, $this> */
    public function calls(): HasMany
    {
        return $this->hasMany(SupportCall::class);
    }

    public function isKnownError(): bool
    {
        return $this->status === ProblemStatus::KnownError;
    }
}
