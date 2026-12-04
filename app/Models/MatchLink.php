<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's confirmed answer that a finance number and a register asset are the same thing. A run reads these first (the "link" layer), so a confirmed pair is
 * never guessed again.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $finance_number_key
 * @property int $asset_id
 * @property int $confirmed_by
 * @property int|null $exception_id
 */
class MatchLink extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];
}
