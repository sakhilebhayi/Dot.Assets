<?php

declare(strict_types=1);

namespace App\Services\Media;

use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * What every photograph of the platform goes through (scan photographs, condition photographs): identified by its CONTENT (never its name or declared type),
 * decoded and re-encoded as a plain JPEG, which drops every metadata block (GPS position, device, time). Phones store a sideways picture with a rotation flag;
 * the flag is dropped with the other metadata, so the pixels are turned first.
 */
class CleanImage
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public const MAX_EDGE = 2000;

    /** @throws MediaRefused */
    public function fromUpload(UploadedFile $file): string
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new MediaRefused('This server cannot process photographs.');
        }

        if ($file->getSize() === false || $file->getSize() > self::MAX_BYTES) {
            throw new MediaRefused('That photograph is larger than 8 MB.');
        }

        $bytes = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 40_000_000) {
            throw new MediaRefused('Only JPEG, PNG or WebP photographs are accepted.');
        }

        return $this->reencode($bytes);
    }

    /** @throws MediaRefused */
    private function reencode(string $bytes): string
    {
        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            throw new MediaRefused('That photograph could not be read.');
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

    private function upright(GdImage $image, string $bytes): GdImage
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
