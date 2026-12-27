<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of a batch's validation report. Not scoped on its own: it is only ever reached through its batch, which is.
 *
 * @property int $id
 * @property int $batch_id
 * @property int $row_number
 * @property string $severity
 * @property string $code
 * @property string|null $field
 * @property string $message
 * @property string|null $value
 */
class ImportIssue extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id'];
}
