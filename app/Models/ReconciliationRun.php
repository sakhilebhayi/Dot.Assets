<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RunStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One reconciliation of the register against finance. Runs over the same period and scope are versions of one series; a signed-off run is never changed.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $series_key
 * @property int $version
 * @property RunStatus $status
 * @property string|null $phase
 * @property int $progress_done
 * @property int $progress_total
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property int $financial_batch_id
 * @property int|null $ledger_batch_id
 * @property int|null $statement_batch_id
 * @property int|null $verification_project_id
 * @property int|null $department_id
 * @property int|null $cost_centre_id
 * @property string $inputs_hash
 * @property array<string, mixed> $rules
 * @property array<string, mixed>|null $summary
 * @property string|null $message
 * @property int $started_by
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $approval_note
 */
class ReconciliationRun extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'status' => RunStatus::class, 'period_start' => 'date', 'period_end' => 'date', 'rules' => 'array', 'summary' => 'array',
            'started_at' => 'datetime', 'completed_at' => 'datetime', 'approved_at' => 'datetime',
        ];
    }

    public function isSignedOff(): bool
    {
        return $this->status === RunStatus::Approved;
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [RunStatus::Completed, RunStatus::Approved], true);
    }

    public function label(): string
    {
        return 'Run '.$this->id.' (version '.$this->version.')';
    }

    /** @return HasMany<ReconciliationException, $this> */
    public function exceptions(): HasMany
    {
        return $this->hasMany(ReconciliationException::class, 'run_id');
    }

    /** @return HasMany<RollForwardLine, $this> */
    public function rollForward(): HasMany
    {
        return $this->hasMany(RollForwardLine::class, 'run_id');
    }

    /** @return BelongsTo<User, $this> */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** @return BelongsTo<ImportBatch, $this> */
    public function financialBatch(): BelongsTo
    {
        return $this->belongsTo(ImportBatch::class, 'financial_batch_id');
    }

    /** @return BelongsTo<VerificationProject, $this> */
    public function verificationProject(): BelongsTo
    {
        return $this->belongsTo(VerificationProject::class, 'verification_project_id');
    }
}
