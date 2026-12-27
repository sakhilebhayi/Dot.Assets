<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ImportKind;
use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * A saved column mapping (field => the header it came from), per organisation and kind.
 *
 * @property int $id
 * @property int $organisation_id
 * @property ImportKind $kind
 * @property string $name
 * @property array<string, string> $mapping
 * @property int $created_by
 */
class ImportMappingTemplate extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['kind' => ImportKind::class, 'mapping' => 'array'];
    }
}
