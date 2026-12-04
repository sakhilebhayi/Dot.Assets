<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ReviewStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A quarterly review of the service: figures computed once from real support data (never edited) and a narrative written by people. A signed-off review cannot change.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $reference
 * @property int $year
 * @property int $quarter
 * @property int $version
 * @property ReviewStatus $status
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property array<string, mixed> $metrics
 * @property array<string, string> $narrative
 * @property int $generated_by
 * @property Carbon $generated_at
 * @property int|null $signed_off_by
 * @property Carbon|null $signed_off_at
 */
class SlaReview extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['status' => ReviewStatus::class, 'period_start' => 'date:Y-m-d', 'period_end' => 'date:Y-m-d', 'metrics' => 'array', 'narrative' => 'array', 'generated_at' => 'datetime', 'signed_off_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    /** @return BelongsTo<User, $this> */
    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_off_by');
    }
}
