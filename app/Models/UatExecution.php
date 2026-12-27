<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UatResult;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One run of a UAT case: who ran it, when, and what happened.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $uat_case_id
 * @property UatResult $result
 * @property int $executed_by
 * @property Carbon $executed_at
 * @property string|null $notes
 */
class UatExecution extends Model
{
    use BelongsToOrganisation;

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['result' => UatResult::class, 'executed_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    /** @return BelongsTo<UatCase, $this> */
    public function testCase(): BelongsTo
    {
        return $this->belongsTo(UatCase::class, 'uat_case_id');
    }
}
