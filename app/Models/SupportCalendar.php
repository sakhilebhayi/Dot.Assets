<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;

/**
 * An organisation's support hours: the working days (ISO 1 = Monday), when the desk opens and closes, and the time zone those times are in.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $working_days
 * @property string $opens
 * @property string $closes
 * @property string $timezone
 */
class SupportCalendar extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return list<int> */
    public function days(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $this->working_days)), fn (int $d) => $d >= 1 && $d <= 7));
    }
}
