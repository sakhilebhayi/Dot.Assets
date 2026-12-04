<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Models\RegisterDocument;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Supporting documents on a movement or a disposal (spec sections 16 and 6). A PDF is identified by its content (it must start with %PDF-) and kept as it was
 * sent; a picture goes through CleanImage. Both live on the private disk and are read only through a download the policy has allowed, always as an attachment,
 * never shown inline. The same file sent twice is stored once, and a subject holds at most ten.
 */
class RegisterDocuments
{
    public const DISK = 'local';

    public const MAX_PER_SUBJECT = 10;

    public const MAX_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly AuditLog $audit, private readonly CleanImage $images) {}

    /** @throws MediaRefused */
    public function store(User $user, string $type, Model $subject, UploadedFile $file): RegisterDocument
    {
        $size = $file->getSize();

        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            throw new MediaRefused('A document must be between 1 byte and 8 MB.');
        }

        $bytes = (string) file_get_contents($file->getRealPath());

        if (str_starts_with($bytes, '%PDF-')) {
            [$content, $mime, $extension] = [$bytes, 'application/pdf', 'pdf'];
        } else {
            [$content, $mime, $extension] = [$this->images->fromUpload($file), 'image/jpeg', 'jpg'];
        }

        $sha = hash('sha256', $content);

        return DB::transaction(function () use ($user, $type, $subject, $file, $content, $mime, $extension, $sha): RegisterDocument {
            $existing = RegisterDocument::query()->where('subject_type', $type)->where('subject_id', $subject->getKey())->where('sha256', $sha)->first();

            if ($existing !== null) {
                return $existing;
            }

            if (RegisterDocument::query()->where('subject_type', $type)->where('subject_id', $subject->getKey())->count() >= self::MAX_PER_SUBJECT) {
                throw new MediaRefused('At most '.self::MAX_PER_SUBJECT.' documents can be attached.');
            }

            $path = "documents/{$subject->getAttribute('organisation_id')}/{$type}/{$subject->getKey()}-".substr($sha, 0, 24).'.'.$extension;
            Storage::disk(self::DISK)->put($path, $content);

            $document = RegisterDocument::query()->create([
                'subject_type' => $type, 'subject_id' => $subject->getKey(), 'original_name' => $this->cleanName($file->getClientOriginalName(), $extension),
                'path' => $path, 'mime' => $mime, 'size_bytes' => strlen($content), 'sha256' => $sha, 'uploaded_by' => $user->getKey(),
            ]);

            $this->audit->record($type.'.document.added', ['subject' => $subject, 'actor' => $user, 'after' => ['document' => $document->original_name, 'sha256' => $sha, 'size' => strlen($content)]]);

            return $document;
        });
    }

    public function contents(RegisterDocument $document): ?string
    {
        return Storage::disk(self::DISK)->get($document->path);
    }

    private function cleanName(string $name, string $extension): string
    {
        $base = pathinfo(str_replace('\\', '/', $name), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN ._\-]+/u', '', $base));
        $base = $base === '' ? 'document' : $base;

        return Str::limit($base, 120, '').'.'.$extension;
    }
}
