<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** One fetch attempt of an import source. */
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
