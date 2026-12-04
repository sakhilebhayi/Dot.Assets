<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photograph taken during a scan: re-encoded (metadata stripped) and kept on the private disk, reached only through a signed address.
 *
 * @property int $id
 * @property int $organisation_id
 * @property int $record_id
 * @property string $path
 * @property string $mime
 * @property int $size_bytes
 * @property string $sha256
 * @property int $uploaded_by
 */
class VerificationPhoto extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return BelongsTo<VerificationRecord, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(VerificationRecord::class, 'record_id');
    }
}
