<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Models\User;
use App\Models\VerificationPhoto;
use App\Models\VerificationRecord;
use App\Services\Audit\AuditLog;
use App\Services\Media\CleanImage;
use App\Services\Media\MediaRefused;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Photographs taken during a scan. Whatever arrives is identified by its CONTENT (never its name or declared type), decoded and re-encoded as a plain JPEG, which
 * drops every metadata block (GPS position, device, time), then kept on the private disk. The same picture sent twice is stored once. They are read only through
 * a signed, short-lived address and only by people the policy lets see the project.
 */
class VerificationPhotos
{
    public const DISK = 'local';

    public const MAX_PER_RECORD = 4;

    public function __construct(private readonly AuditLog $audit, private readonly CleanImage $images) {}

    /** @throws VerificationRefused */
    public function store(User $user, VerificationRecord $record, UploadedFile $file): VerificationPhoto
    {
        try {
            $clean = $this->images->fromUpload($file);
        } catch (MediaRefused $e) {
            throw new VerificationRefused($e->getMessage());
        }

        $sha = hash('sha256', $clean);

        return DB::transaction(function () use ($user, $record, $clean, $sha): VerificationPhoto {
            $existing = VerificationPhoto::query()->where('record_id', $record->getKey())->where('sha256', $sha)->first();

            if ($existing !== null) {
                return $existing;
            }

            if (VerificationPhoto::query()->where('record_id', $record->getKey())->count() >= self::MAX_PER_RECORD) {
                throw new VerificationRefused('A scan can hold at most '.self::MAX_PER_RECORD.' photographs.');
            }

            $path = "verification/{$record->organisation_id}/{$record->project_id}/{$record->getKey()}-".substr($sha, 0, 24).'.jpg';
            Storage::disk(self::DISK)->put($path, $clean);

            $photo = VerificationPhoto::query()->create([
                'record_id' => $record->getKey(), 'path' => $path, 'mime' => 'image/jpeg', 'size_bytes' => strlen($clean), 'sha256' => $sha, 'uploaded_by' => $user->getKey(),
            ]);

            $this->audit->record('verification.photo.added', ['subject' => $photo, 'actor' => $user, 'after' => ['record_id' => $record->getKey(), 'sha256' => $sha, 'size' => strlen($clean)]]);

            return $photo;
        });
    }

    public function contents(VerificationPhoto $photo): ?string
    {
        return Storage::disk(self::DISK)->get($photo->path);
    }
}
