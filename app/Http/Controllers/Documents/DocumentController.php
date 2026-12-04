<?php

declare(strict_types=1);

namespace App\Http\Controllers\Documents;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\RegisterDocument;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Documents\DocumentRefused;
use App\Services\Documents\Documents;
use App\Services\Documents\DocumentSubjects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** The document library (spec section 42): every document the person may see, a page for each with its versions, and the signed link that opens the file. */
class DocumentController extends Controller
{
    /** The most rows looked at to answer one page; only the three columns the policy needs are read, so a large library is still cheap. */
    private const SCAN = 20000;

    public function __construct(private readonly Documents $documents, private readonly AccessResolver $access, private readonly AuditLog $audit) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', RegisterDocument::class);
        $user = $request->user();
        $type = DocumentSubjects::known((string) $request->query('type')) ? (string) $request->query('type') : null;
        $category = isset(Documents::CATEGORIES[(string) $request->query('category')]) ? (string) $request->query('category') : null;
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 80));

        // Which kinds of thing this person's role covers; an asset is narrowed further to the ones in their own departments.
        $types = collect(DocumentSubjects::TYPES)->filter(fn (array $t, string $key) => ($type === null || $type === $key) && $this->access->can($user, $t['permission']))->keys()->all();

        $candidates = RegisterDocument::query()->whereIn('subject_type', $types)->whereNull('superseded_at')->whereNull('removed_at')
            ->when($category !== null, fn ($query) => $query->where('category', $category))
            ->when($q !== '', function ($query) use ($q): void {
                $like = '%'.addcslashes(mb_strtolower($q), '\\%_').'%';
                $query->where(fn ($w) => $w->whereRaw("lower(title) like ? escape '\\'", [$like])->orWhereRaw("lower(original_name) like ? escape '\\'", [$like]));
            })
            ->when(in_array('asset', $types, true), fn ($query) => $query->where(fn ($w) => $w->where('subject_type', '<>', 'asset')->orWhereIn('subject_id', Asset::query()->visibleTo($user)->select('assets.id'))))
            ->orderByDesc('id');

        // The subject's own policy has the last word, row by row. The whole (bounded) answer is walked in id order and only the ids that pass are kept, so what is
        // on page 3 does not depend on how many rows the newest few hundred happened to hide (round 4: the filter used to run over the newest 400 rows only).
        $subjects = [];
        $visibleIds = [];
        $scanned = 0;

        foreach ((clone $candidates)->select(['id', 'subject_type', 'subject_id'])->limit(self::SCAN)->toBase()->cursor() as $row) {
            $scanned++;
            $key = $row->subject_type.':'.$row->subject_id;
            $subjects[$key] ??= DocumentSubjects::find((string) $row->subject_type, (int) $row->subject_id);

            if ($subjects[$key] !== null && DocumentSubjects::canSee($user, (string) $row->subject_type, $subjects[$key])) {
                $visibleIds[] = (int) $row->id;
            }
        }

        $perPage = 25;
        $page = max(1, (int) $request->query('page', 1));
        $pageIds = array_slice($visibleIds, ($page - 1) * $perPage, $perPage);
        $rows = RegisterDocument::query()->whereIn('id', $pageIds)->with('uploader:id,name')->orderByDesc('id')->get();
        $paginator = new LengthAwarePaginator($rows, count($visibleIds), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return view('documents.index', [
            'documents' => $paginator, 'subjects' => $subjects, 'type' => $type, 'category' => $category, 'q' => $q,
            'canUpload' => $user->can('upload', RegisterDocument::class), 'capped' => $scanned >= self::SCAN,
        ]);
    }

    public function show(Request $request, RegisterDocument $document): View
    {
        Gate::authorize('view', $document);
        $subject = $this->documents->subjectOf($document);
        $type = (string) $document->subject_type;

        return view('documents.show', [
            'document' => $document, 'subject' => $subject, 'type' => $type, 'subjectReference' => DocumentSubjects::reference($type, $subject), 'subjectUrl' => DocumentSubjects::url($type, $subject),
            'versions' => $this->documents->versions($document), 'canUpload' => $request->user()->can('upload', RegisterDocument::class) && $document->superseded_at === null && $document->removed_at === null,
            'canRemove' => $request->user()->can('remove', $document) && $document->removed_at === null, 'documents' => $this->documents,
            'history' => AuditEntry::query()->where('subject_type', Str::snake(class_basename($subject)))->where('subject_id', $subject->getKey())->where('action', 'like', 'document.%')->orderByDesc('seq')->limit(30)->get(['action', 'created_at', 'actor_id', 'reason', 'after']),
        ]);
    }

    /** The file itself: only through a signed link (made on the page, ten minutes), only for someone who may see the document, always as an attachment. */
    public function file(Request $request, RegisterDocument $document): Response
    {
        Gate::authorize('view', $document);
        abort_if($document->removed_at !== null, 404);
        $bytes = $this->documents->contents($document);
        abort_if($bytes === null, 404);

        $this->audit->record('document.downloaded', ['subject' => $this->documents->subjectOf($document), 'actor' => $request->user(), 'after' => ['document' => $document->title ?: $document->original_name, 'version' => $document->version]]);

        return response($bytes, 200, [
            'Content-Type' => $document->mime, 'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'attachment; filename="'.str_replace(['"', '\\', "\r", "\n"], '', $document->original_name).'"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('upload', RegisterDocument::class);
        $data = $request->validate([
            'type' => ['required', 'string', 'max:30'], 'reference' => ['nullable', 'string', 'max:60'], 'subject_id' => ['nullable', 'integer'], 'title' => ['nullable', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:24'], 'notes' => ['nullable', 'string', 'max:500'], 'file' => ['required', 'file'],
        ]);

        return $this->run(function () use ($request, $data): RegisterDocument {
            $type = $data['type'];
            $subject = ! blank($data['subject_id'] ?? null) ? DocumentSubjects::find($type, (int) $data['subject_id']) : DocumentSubjects::lookup($type, (string) ($data['reference'] ?? ''));

            if (! DocumentSubjects::known($type) || $subject === null || ! DocumentSubjects::canSee($request->user(), $type, $subject)) {
                throw new DocumentRefused('Nothing you may see has that number. Check the kind and the number.');
            }

            return $this->documents->attach($request->user(), $type, $subject, $request->file('file'), $data['title'] ?? null, $data['category'] ?? null, $data['notes'] ?? null);
        }, 'The document is attached.', fn (RegisterDocument $document) => route('documents.show', $document));
    }

    public function version(Request $request, RegisterDocument $document): RedirectResponse
    {
        Gate::authorize('upload', RegisterDocument::class);
        Gate::authorize('view', $document);
        $data = $request->validate(['file' => ['required', 'file'], 'notes' => ['nullable', 'string', 'max:500']]);

        return $this->run(fn () => $this->documents->newVersion($request->user(), $document, $request->file('file'), $data['notes'] ?? null), 'The new version is saved. The older versions are kept.', fn (RegisterDocument $new) => route('documents.show', $new));
    }

    public function remove(Request $request, RegisterDocument $document): RedirectResponse
    {
        Gate::authorize('remove', $document);
        $data = $request->validate(['reason' => ['required', 'string', 'max:300']]);

        return $this->run(fn () => $this->documents->remove($request->user(), $document, $data['reason']), 'The document is removed. Its files are kept until the retention period ends.', fn () => route('documents.index'));
    }

    /**
     * @param  callable(): mixed  $do
     * @param  callable(mixed): string  $to
     */
    private function run(callable $do, string $done, callable $to): RedirectResponse
    {
        try {
            $result = $do();
        } catch (DocumentRefused $e) {
            return back()->withInput()->withErrors(['documents' => $e->getMessage()]);
        }

        return redirect($to($result))->with('status', $done);
    }
}
