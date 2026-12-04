<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photograph of an asset's condition: re-encoded (metadata stripped) by the same code as a scan photograph, on the private disk.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $assessment_id
 * @property string $path
 * @property string $mime
 * @property int $size_bytes
 * @property string $sha256
 * @property int $uploaded_by
 */
class ConditionPhoto extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return BelongsTo<ConditionAssessment, $this> */
    public function assessment(): BelongsTo
    {
        return $this->belongsTo(ConditionAssessment::class, 'assessment_id');
    }
}
