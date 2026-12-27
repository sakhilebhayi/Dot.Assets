<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Models\RegisterDocument;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The document library (spec section 42). A document belongs to one thing (DocumentSubjects) and has a title, a category and notes. Sending a changed file as a NEW
 * VERSION keeps the old ones: they stay downloadable, and only the newest is "current". Removing a document hides every version of it (nothing is deleted at once; a
 * retention period set by the owner decides when the files go, and 0 keeps them for ever). Every step is audited against the thing the document belongs to.
 */
class Documents
{
    public const DISK = 'local';

    public const MAX_CURRENT_PER_SUBJECT = 25;

    /** @var array<string, string> */
    public const CATEGORIES = [
        'contract' => 'Contract or agreement',
        'invoice' => 'Invoice or quote',
        'certificate' => 'Certificate or warranty',
        'report' => 'Report',
        'minutes' => 'Minutes or agenda',
        'evidence' => 'Evidence or photograph',
        'correspondence' => 'Correspondence',
        'other' => 'Other',
    ];

    public function __construct(private readonly AuditLog $audit, private readonly DocumentFiles $files) {}

    /** @throws DocumentRefused */
    public function attach(User $user, string $type, Model $subject, UploadedFile $file, ?string $title = null, ?string $category = null, ?string $notes = null): RegisterDocument
    {
        $this->assertSubject($type, $subject);
        $category = $this->category($category);
        $stored = $this->files->inspect($file);

        return DB::transaction(function () use ($user, $type, $subject, $file, $title, $category, $notes, $stored): RegisterDocument {
            if ($this->current($type, (int) $subject->getKey())->count() >= self::MAX_CURRENT_PER_SUBJECT) {
                throw new DocumentRefused('At most '.self::MAX_CURRENT_PER_SUBJECT.' documents can be attached to one thing. Remove one first.');
            }

            $document = $this->write($user, $type, $subject, $file, $stored, (string) Str::uuid(), 1, $this->title($title, $file, $stored['extension']), $category, $notes);

            $this->audit->record('document.added', ['subject' => $subject, 'actor' => $user, 'after' => ['document' => $document->title, 'version' => 1, 'category' => $category, 'sha256' => $document->sha256, 'size' => $document->size_bytes]]);

            return $document;
        });
    }

    /** @throws DocumentRefused */
    public function newVersion(User $user, RegisterDocument $current, UploadedFile $file, ?string $notes = null): RegisterDocument
    {
        $subject = $this->subjectOf($current);
        $stored = $this->files->inspect($file);

        return DB::transaction(function () use ($user, $current, $subject, $file, $notes, $stored): RegisterDocument {
            $fresh = RegisterDocument::query()->whereKey($current->getKey())->lockForUpdate()->firstOrFail();

            if ($fresh->superseded_at !== null || $fresh->removed_at !== null) {
                throw new DocumentRefused('Only the newest version of a document that has not been removed can have a new version.');
            }

            $key = $fresh->document_key ?? (string) Str::uuid();
            $next = $fresh->version + 1;

            $document = $this->write($user, (string) $fresh->subject_type, $subject, $file, $stored, $key, $next, (string) ($fresh->title ?: $fresh->original_name), $fresh->category, $notes);

            RegisterDocument::query()->whereKey($fresh->getKey())->update(['superseded_at' => now(), 'document_key' => $key]);

            $this->audit->record('document.version_added', ['subject' => $subject, 'actor' => $user, 'after' => ['document' => $document->title, 'version' => $next, 'sha256' => $document->sha256, 'size' => $document->size_bytes]]);

            return $document;
        });
    }

    /**
     * Hide a document (every version of it). The files stay on the disk until a retention period set by the owner has passed.
     *
     * @throws DocumentRefused
     */
    public function remove(User $user, RegisterDocument $document, string $reason): int
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new DocumentRefused('Say why the document is removed.');
        }

        if ($document->removed_at !== null) {
            throw new DocumentRefused('That document is already removed.');
        }

        $subject = $this->subjectOf($document);

        return DB::transaction(function () use ($user, $document, $subject, $reason): int {
            $rows = RegisterDocument::query()->where('subject_type', $document->subject_type)->where('subject_id', $document->subject_id)
                ->when($document->document_key !== null, fn ($q) => $q->where('document_key', $document->document_key), fn ($q) => $q->whereKey($document->getKey()))
                ->whereNull('removed_at')->update(['removed_at' => now(), 'removed_by' => $user->getKey(), 'removed_reason' => mb_substr($reason, 0, 300)]);

            $this->audit->record('document.removed', ['subject' => $subject, 'actor' => $user, 'reason' => $reason, 'after' => ['document' => $document->title ?: $document->original_name, 'versions' => $rows]]);

            return $rows;
        });
    }

    /** @return Collection<int, RegisterDocument> the documents of one thing that are current and not removed, newest first */
    public function current(string $type, int $subjectId): Collection
    {
        return RegisterDocument::query()->where('subject_type', $type)->where('subject_id', $subjectId)->whereNull('superseded_at')->whereNull('removed_at')->with('uploader:id,name')->orderByDesc('id')->get();
    }

    /** @return Collection<int, RegisterDocument> every version of a document, newest first */
    public function versions(RegisterDocument $document): Collection
    {
        return RegisterDocument::query()->where('subject_type', $document->subject_type)->where('subject_id', $document->subject_id)
            ->when($document->document_key !== null, fn ($q) => $q->where('document_key', $document->document_key), fn ($q) => $q->whereKey($document->getKey()))
            ->with('uploader:id,name')->orderByDesc('version')->orderByDesc('id')->get();
    }

    public function contents(RegisterDocument $document): ?string
    {
        return Storage::disk(self::DISK)->get($document->path);
    }

    /** A link that opens the file for ten minutes. It only works for a signed-in person who may see the document, and it is never a public link. */
    public function signedUrl(RegisterDocument $document): string
    {
        return URL::temporarySignedRoute('documents.file', now()->addMinutes(10), ['document' => $document->getKey()]);
    }

    public function subjectOf(RegisterDocument $document): Model
    {
        return DocumentSubjects::find((string) $document->subject_type, (int) $document->subject_id) ?? throw new DocumentRefused('The thing this document belongs to is no longer there.');
    }

    /** @throws DocumentRefused */
    private function assertSubject(string $type, Model $subject): void
    {
        if (! DocumentSubjects::known($type) || DocumentSubjects::typeOf($subject) !== $type) {
            throw new DocumentRefused('Documents cannot be attached to that.');
        }
    }

    private function category(?string $category): string
    {
        $category = $category === null || $category === '' ? 'other' : $category;

        if (! isset(self::CATEGORIES[$category])) {
            throw new DocumentRefused('Choose one of the document categories.');
        }

        return $category;
    }

    private function title(?string $title, UploadedFile $file, string $extension): string
    {
        $title = trim((string) $title);

        if ($title === '') {
            $title = pathinfo(str_replace('\\', '/', $file->getClientOriginalName()), PATHINFO_FILENAME);
        }

        $title = trim((string) preg_replace('/[^\pL\pN ._\-()&,]+/u', '', $title));

        return Str::limit($title === '' ? 'Document' : $title, 160, '');
    }

    /**
     * @param  array{content: string, mime: string, extension: string}  $stored
     *
     * @throws DocumentRefused
     */
    private function write(User $user, string $type, Model $subject, UploadedFile $file, array $stored, string $key, int $version, string $title, ?string $category, ?string $notes): RegisterDocument
    {
        $sha = hash('sha256', $stored['content']);

        $same = RegisterDocument::query()->where('subject_type', $type)->where('subject_id', $subject->getKey())->where('sha256', $sha)->first();

        if ($same !== null) {
            throw new DocumentRefused($same->removed_at !== null
                ? 'That exact file was attached before and then removed. It is kept until the retention period ends, so it cannot be attached again.'
                : 'That exact file is already attached.');
        }

        $path = "documents/{$subject->getAttribute('organisation_id')}/{$type}/{$subject->getKey()}-".substr($sha, 0, 24).'.'.$stored['extension'];
        Storage::disk(self::DISK)->put($path, $stored['content']);

        return RegisterDocument::query()->create([
            'subject_type' => $type, 'subject_id' => $subject->getKey(), 'original_name' => $this->originalName($file, $stored['extension']), 'path' => $path,
            'mime' => $stored['mime'], 'size_bytes' => strlen($stored['content']), 'sha256' => $sha, 'uploaded_by' => $user->getKey(),
            'title' => $title, 'category' => $category, 'notes' => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null,
            'document_key' => $key, 'version' => $version,
        ]);
    }

    private function originalName(UploadedFile $file, string $extension): string
    {
        $base = pathinfo(str_replace('\\', '/', $file->getClientOriginalName()), PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN ._\-]+/u', '', $base));

        return Str::limit($base === '' ? 'document' : $base, 120, '').'.'.$extension;
    }
}
