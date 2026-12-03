<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganisation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A supporting document on a movement or a disposal: kept on the private disk, read only through an authorised download.
 *
 * @property int $id
 * @property int $organisation_id
 * @property string $subject_type
 * @property int $subject_id
 * @property string $original_name
 * @property string $path
 * @property string $mime
 * @property int $size_bytes
 * @property string $sha256
 * @property int $uploaded_by
 */
class RegisterDocument extends Model
{
    use BelongsToOrganisation;

    /** @var list<string> */
    protected $guarded = ['id', 'organisation_id'];

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
