<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Models\ImportIssue;
use App\Models\ImportMappingTemplate;
use App\Services\Access\ApprovalRefused;
use App\Services\Import\ColumnMapper;
use App\Services\Import\ImportRunner;
use App\Services\Import\Kinds\Handlers;
use App\Services\Import\Reading\FileOpener;
use App\Services\Import\Reading\ImportFileException;
use App\Services\Register\AssetChanges;
use App\Services\Register\AssetRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    public function __construct(private readonly ImportRunner $runner, private readonly AssetRegister $register) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ImportBatch::class);

        $status = ImportStatus::tryFrom((string) $request->query('status'));
        $batches = ImportBatch::query()->with('uploader:id,name')->when($status, fn ($q) => $q->where('status', $status->value))->orderByDesc('id')->paginate((int) config('assets.per_page'))->withQueryString();

        return view('register.imports.index', [
            'batches' => $batches, 'status' => $status, 'statuses' => ImportStatus::cases(), 'canUpload' => $request->user()->can('create', ImportBatch::class),
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', ImportBatch::class);

        return view('register.imports.create', [
            'kinds' => ImportKind::cases(), 'max' => (int) round((int) config('assets.import.max_bytes') / 1048576), 'rows' => (int) config('assets.import.max_rows'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ImportBatch::class);

        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', array_map(fn (ImportKind $k) => $k->value, ImportKind::cases()))],
            'file' => ['required', 'file'],
        ], ['file.required' => 'Choose the file to import.', 'kind.required' => 'Say what the file contains.']);

        $batch = $this->runner->upload($request->user(), $request->file('file'), ImportKind::from($data['kind']));

        return redirect()->route($batch->wasRecentlyCreated ? 'imports.mapping' : 'imports.show', $batch)
            ->with('status', $batch->wasRecentlyCreated ? 'The file is uploaded. Say which column is which.' : 'This file was already uploaded. Here it is.');
    }

    public function show(Request $request, ImportBatch $batch): View
    {
        Gate::authorize('view', $batch);

        $severity = in_array($request->query('severity'), ['error', 'warning'], true) ? (string) $request->query('severity') : null;
        $issues = ImportIssue::query()->where('batch_id', $batch->getKey())->when($severity, fn ($q) => $q->where('severity', $severity))
            ->orderBy('row_number')->orderBy('id')->paginate(50)->withQueryString();

        return view('register.imports.show', [
            'batch' => $batch, 'issues' => $issues, 'severity' => $severity, 'fields' => Handlers::for($batch->kind)->fields(),
            'progress' => $this->runner->progress($batch), 'effects' => $batch->effects()->count(),
            'can' => [
                'upload' => $request->user()->can('update', $batch), 'decide' => $request->user()->can('decide', $batch), 'rollback' => $request->user()->can('rollback', $batch),
            ],
            'uploader' => $batch->uploader, 'decider' => $batch->decider,
        ]);
    }

    public function status(ImportBatch $batch): JsonResponse
    {
        Gate::authorize('view', $batch);

        return response()->json($this->runner->progress($batch));
    }

    public function mapping(Request $request, ImportBatch $batch): View|RedirectResponse
    {
        Gate::authorize('update', $batch);

        if (! in_array($batch->status, [ImportStatus::Uploaded, ImportStatus::Mapped, ImportStatus::Validated], true)) {
            return redirect()->route('imports.show', $batch)->with('error', 'This import has moved on, so its columns can no longer be changed.');
        }

        $fields = Handlers::for($batch->kind)->fields();
        $headers = $batch->headers ?? [];
        $current = $batch->mapping ?? ColumnMapper::suggest($headers, $fields);
        $templates = ImportMappingTemplate::query()->where('kind', $batch->kind->value)->orderBy('name')->get();
        $chosen = $templates->firstWhere('id', (int) $request->query('template'));

        if ($chosen !== null) {
            $current = array_filter($chosen->mapping, fn ($h) => in_array($h, $headers, true));
        }

        try {
            $reader = FileOpener::open($this->runner->absolute($batch), $batch->original_name, $batch->sheet);
            $preview = [];

            foreach ($reader->rows() as $row) {
                $preview[] = $row;

                if (count($preview) >= (int) config('assets.import.preview_rows')) {
                    break;
                }
            }
        } catch (ImportFileException $e) {
            return redirect()->route('imports.show', $batch)->with('error', $e->getMessage());
        }

        return view('register.imports.mapping', [
            'batch' => $batch, 'fields' => $fields, 'headers' => $headers, 'current' => $current, 'templates' => $templates, 'preview' => $preview, 'sheets' => $this->runner->sheets($batch),
            'lifecycles' => AssetChanges::ENTRY_STATES,
        ]);
    }

    public function saveMapping(Request $request, ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        $data = $request->validate([
            'mapping' => ['array'], 'mapping.*' => ['nullable', 'string', 'max:190'], 'mode' => ['nullable', 'in:create_or_update,create_only'],
            'lifecycle' => ['nullable', 'string', 'max:24'], 'as_at' => ['nullable', 'string', 'max:20'], 'period_start' => ['nullable', 'string', 'max:20'], 'template_name' => ['nullable', 'string', 'max:120'], 'check' => ['nullable', 'boolean'],
        ]);

        $this->runner->saveMapping($request->user(), $batch, $data['mapping'] ?? [], $data, $data['template_name'] ?? null);

        if ($request->boolean('check')) {
            $this->runner->queueValidation($batch->refresh());

            return redirect()->route('imports.show', $batch)->with('status', 'The columns are saved and the file is being checked.');
        }

        return redirect()->route('imports.show', $batch)->with('status', 'The columns are saved. Check the file when you are ready.');
    }

    public function sheet(Request $request, ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        $data = $request->validate(['sheet' => ['required', 'string', 'max:120']]);
        $this->runner->chooseSheet($batch, $data['sheet']);

        return redirect()->route('imports.mapping', $batch)->with('status', 'Sheet "'.$data['sheet'].'" is chosen. Say which column is which.');
    }

    public function validateBatch(ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        $this->runner->queueValidation($batch);

        return redirect()->route('imports.show', $batch)->with('status', 'The file is being checked.');
    }

    public function submit(Request $request, ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        $this->runner->submit($request->user(), $batch);

        return redirect()->route('imports.show', $batch)->with('status', 'Sent for approval. Someone other than you has to approve it before anything is imported.');
    }

    public function decide(Request $request, ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('view', $batch);

        if (! $request->user()->can('decide', $batch)) {
            return back()->withErrors(['decision' => 'You cannot decide this import: it is not waiting for approval, you uploaded it yourself, or you do not hold the right to approve imports.']);
        }

        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->runner->decide($request->user(), $batch, $data['decision'] === 'approve', $data['note'] ?? null);
        } catch (ApprovalRefused $e) {
            return back()->withErrors(['decision' => $e->getMessage()]);
        }

        return redirect()->route('imports.show', $batch)->with('status', $data['decision'] === 'approve' ? 'Approved. The import is running.' : 'Rejected. Nothing was imported.');
    }

    public function rollback(Request $request, ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('rollback', $batch);

        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Say why the import is rolled back.']);

        try {
            $this->runner->rollback($request->user(), $batch, $data['reason']);
        } catch (ValidationException $e) {
            return redirect()->route('imports.show', $batch)->withErrors($e->errors());
        }

        return redirect()->route('imports.show', $batch)->with('status', 'The import is rolled back.');
    }

    public function cancel(Request $request, ImportBatch $batch): RedirectResponse
    {
        Gate::authorize('update', $batch);

        $this->runner->cancel($request->user(), $batch);

        return redirect()->route('imports.index')->with('status', 'The import is cancelled and the file is deleted.');
    }

    public function report(ImportBatch $batch): StreamedResponse
    {
        Gate::authorize('view', $batch);

        $fields = Handlers::for($batch->kind)->fields();

        return response()->streamDownload(function () use ($batch, $fields): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Row', 'Severity', 'Column', 'Problem', 'Value found', 'Code'], ',', '"', '');

            foreach (ImportIssue::query()->where('batch_id', $batch->getKey())->orderBy('row_number')->orderBy('id')->lazyById(500) as $issue) {
                fputcsv($out, array_map([$this->register, 'guard'], [
                    $issue->row_number === 0 ? 'File' : (string) $issue->row_number, $issue->severity, (string) ($fields[$issue->field]['label'] ?? $issue->field), $issue->message, (string) $issue->value, $issue->code,
                ]), ',', '"', '');
            }

            fclose($out);
        }, 'import-'.$batch->getKey().'-report.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function template(string $kind): StreamedResponse
    {
        Gate::authorize('create', ImportBatch::class);

        $enum = ImportKind::tryFrom($kind) ?? abort(404);
        $handler = Handlers::for($enum);
        $fields = $handler->fields();
        $example = $handler->example();

        return response()->streamDownload(function () use ($fields, $example): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(fn ($f) => $f['label'], $fields), ',', '"', '');
            fputcsv($out, array_map(fn ($key) => $example[$key] ?? '', array_keys($fields)), ',', '"', '');
            fclose($out);
        }, 'template-'.$enum->value.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
