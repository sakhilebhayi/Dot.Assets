<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A day the desk is closed. The list is data an administrator keeps year by year; the seeded ones are marked `confirmed = false` until someone has checked them.
 *
 * @property int $id
 * @property int $organisation_id
 * @property Carbon $on_date
 * @property string $name
 * @property bool $confirmed
 */
class SupportHoliday extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return ['on_date' => 'date:Y-m-d', 'confirmed' => 'boolean'];
    }
}
