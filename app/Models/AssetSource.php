<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The record on another Dot platform an asset was registered from. Written only by App\Services\Integrations\Finance\DeliveredEquipment.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $asset_id
 * @property string $platform
 * @property string $record_uuid
 * @property int|null $unit_no
 */
class AssetSource extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $fillable = ['asset_id', 'platform', 'record_uuid', 'unit_no'];

    /** @return BelongsTo<Asset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }
}
