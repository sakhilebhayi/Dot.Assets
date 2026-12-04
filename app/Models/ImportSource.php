<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/** A scheduled place to fetch an import file from (SFTP or an HTTPS export). The password or key is stored encrypted, the server's host key is pinned, and a fetched file only ever becomes an import batch that a person still has to submit and a second person approve. */
class ImportSource extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'active' => 'boolean', 'last_run_at' => 'datetime'];
    }
}
