<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One uploaded file and everything that happened to it.
 *
 * @property int $id
 * @property int $organisation_id
 * @property ImportKind $kind
 * @property ImportStatus $status
 * @property string $original_name
 * @property string $stored_path
 * @property string $file_hash
 * @property int $size_bytes
 * @property string $format
 * @property string|null $sheet
 * @property list<string>|null $headers
 * @property array<string, string>|null $mapping
 * @property array<string, mixed>|null $options
 * @property string|null $batch_key
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $error_rows
 * @property int $warning_rows
 * @property int $duplicate_rows
 * @property int $create_count
 * @property int $update_count
 * @property int $unchanged_count
 * @property int $issue_count
 * @property int $progress_done
 * @property int $progress_total
 * @property string|null $phase
 * @property string|null $message
 * @property int $uploaded_by
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon|null $validated_at
 * @property Carbon|null $applied_at
 * @property int|null $rolled_back_by
 * @property Carbon|null $rolled_back_at
 */
class ImportBatch extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'kind' => ImportKind::class,
            'status' => ImportStatus::class,
            'headers' => 'array',
            'mapping' => 'array',
            'options' => 'array',
            'decided_at' => 'datetime',
            'validated_at' => 'datetime',
            'applied_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return HasMany<ImportIssue, $this> */
    public function issues(): HasMany
    {
        return $this->hasMany(ImportIssue::class, 'batch_id');
    }

    /** @return HasMany<ImportEffect, $this> */
    public function effects(): HasMany
    {
        return $this->hasMany(ImportEffect::class, 'batch_id');
    }

    public function option(string $key, mixed $default = null): mixed
    {
        return ($this->options ?? [])[$key] ?? $default;
    }

    public function canBeRolledBack(): bool
    {
        return $this->status === ImportStatus::Applied;
    }
}
