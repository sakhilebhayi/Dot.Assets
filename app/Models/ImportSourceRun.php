<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One fetch attempt of an import source.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $source_id
 * @property string $status
 * @property string|null $message
 * @property int|null $batch_id
 * @property int $bytes
 * @property Carbon $created_at
 */
class ImportSourceRun extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
