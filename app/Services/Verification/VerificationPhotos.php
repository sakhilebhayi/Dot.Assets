<?php

namespace App\Services\Verification;

use App\Models\User;
use App\Models\VerificationPhoto;
use App\Models\VerificationRecord;
use App\Services\Audit\AuditLog;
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

    public const MAX_BYTES = 8 * 1024 * 1024;

    public const MAX_EDGE = 2000;

    public function __construct(private readonly AuditLog $audit) {}

    /** @throws VerificationRefused */
    public function store(User $user, VerificationRecord $record, UploadedFile $file): VerificationPhoto
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new VerificationRefused('This server cannot process photographs.');
        }

        if ($file->getSize() === false || $file->getSize() > self::MAX_BYTES) {
            throw new VerificationRefused('That photograph is larger than 8 MB.');
        }

        $bytes = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 40_000_000) {
            throw new VerificationRefused('Only JPEG, PNG or WebP photographs are accepted.');
        }

        $clean = $this->reencode($bytes);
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

    private function reencode(string $bytes): string
    {
        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            throw new VerificationRefused('That photograph could not be read.');
        }

        $image = $this->upright($image, $bytes);
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_EDGE / max($width, $height));

        if ($scale < 1) {
            $resized = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            $image = $resized !== false ? $resized : $image;
        }

        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        ob_start();
        imagejpeg($flat, null, 82);

        return (string) ob_get_clean();
    }

    /** Phones store a sideways picture with a rotation flag; the flag is dropped with the other metadata, so turn the pixels first. */
    private function upright(\GdImage $image, string $bytes): \GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $turned = imagerotate($image, $angle, 0);

        return $turned !== false ? $turned : $image;
    }
}
