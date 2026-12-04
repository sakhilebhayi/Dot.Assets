<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * How many days an organisation keeps one kind of record. 0 means for ever.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $category
 * @property int $days
 */
class RetentionSetting extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];
}
