<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A place, nested: a site holds buildings, a building holds floors and rooms (at most MAX_DEPTH levels).
 *
 * @property int $id
 * @property int $organisation_id
 * @property int|null $parent_id
 * @property string $code
 * @property string $name
 * @property int $depth
 * @property Carbon|null $archived_at
 */
class Location extends Model
{
    use BelongsToOrganisation;

    public const MAX_DEPTH = 5;

    /** @var list<string> */
    protected $fillable = ['code', 'name', 'parent_id', 'depth', 'archived_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'depth' => 'integer'];
    }

    /** @return BelongsTo<Location, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** "Head office > Floor 2 > Server room", for lists and pickers. */
    public function path(): string
    {
        $names = [$this->name];
        $node = $this;
        $guard = 0;

        while ($node->parent_id !== null && $guard++ < self::MAX_DEPTH + 1) {
            $node = $node->parent()->first();

            if (! $node instanceof self) {
                break;
            }

            array_unshift($names, $node->name);
        }

        return implode(' > ', $names);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull($this->qualifyColumn('archived_at'));
    }
}
