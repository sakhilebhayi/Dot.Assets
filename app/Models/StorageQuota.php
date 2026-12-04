<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * How much private storage an organisation may use.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $quota_bytes
 */
class StorageQuota extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];
}
