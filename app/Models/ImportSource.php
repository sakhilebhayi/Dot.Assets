<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A scheduled place to fetch an import file from (SFTP or an HTTPS export). The password or key is stored encrypted, the server's host key is pinned, and a fetched file only ever becomes an import batch that a person still has to submit and a second person approve.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $name
 * @property string $driver
 * @property string $kind
 * @property int|null $template_id
 * @property string|null $host
 * @property int|null $port
 * @property string|null $username
 * @property string|null $auth
 * @property string|null $secret
 * @property string|null $host_key
 * @property string|null $remote_path
 * @property string|null $url
 * @property string $frequency
 * @property bool $active
 * @property int $failures
 * @property string|null $last_status
 * @property string|null $last_message
 * @property string|null $last_hash
 * @property Carbon|null $last_run_at
 * @property int $created_by
 */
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
