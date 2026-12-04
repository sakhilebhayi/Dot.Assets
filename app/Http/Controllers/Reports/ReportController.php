<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\SavedReport;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Reports\InvalidReportSpec;
use App\Services\Reports\ReportCatalogue;
use App\Services\Reports\ReportDefinition;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportSpec;
use App\Services\Reports\XlsxWriter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The catalogue, the builder and its results, the print page and the exports (spec section 14). A report is named only by its catalogue key, and what a
 * person chooses in the builder is validated against that report's whitelist (ReportSpec) before anything runs.
 */
class ReportController extends Controller
{
    public function __construct(private readonly ReportCatalogue $catalogue, private readonly ReportRunner $runner, private readonly AuditLog $audit, private readonly AccessResolver $access) {}

    public function index(Request $request): View
    {
        $user = $this->user($request);
        $sections = $this->catalogue->availableTo($user);
        $runnable = array_map(fn (ReportDefinition $d) => $d->key(), array_merge(...array_values($sections) ?: [[]]));

        $saved = SavedReport::query()->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('shared', true))
            ->whereIn('report_key', $runnable)->with('owner:id,name')->with(['schedules' => fn ($q) => $q->where('created_by', $user->id)])->orderBy('name')->get();

        return view('reports.index', ['sections' => $sections, 'saved' => $saved, 'user' => $user, 'catalogue' => $this->catalogue]);
    }

    public function show(Request $request, string $report): View
    {
        $user = $this->user($request);
        $definition = $this->definition($report, $user);
        $error = null;

        try {
            $spec = ReportSpec::fromInput($definition, $this->input($request));
        } catch (InvalidReportSpec $e) {
            $error = $e->getMessage();
            $spec = ReportSpec::fromInput($definition, []);
        }

        $grouped = $spec->group !== null ? $this->runner->grouped($definition, $spec, $user) : null;
        $page = $grouped === null ? $this->runner->page($definition, $spec, $user, max(1, (int) $request->query('page', 1))) : null;
        $totals = $this->runner->totals($definition, $spec, $user);

        return view('reports.show', [
            'definition' => $definition, 'spec' => $spec, 'error' => $error, 'grouped' => $grouped, 'page' => $page, 'totals' => $totals,
            'headers' => $this->runner->headers($definition, $spec), 'canExport' => $this->runner->canExport($user, $definition),
            'canBuild' => $this->can($user, Permission::ReportsBuild), 'query' => $spec->toQuery(),
            'limit' => (int) config('assets.export_limit'),
        ]);
    }

    /** The print page: the same rows, plain, up to a few thousand (more is for the export). */
    public function print(Request $request, string $report): View
    {
        $user = $this->user($request);
        $definition = $this->definition($report, $user);
        $spec = $this->spec($definition, $request);
        $cap = min(2000, (int) config('assets.export_limit'));
        $grouped = $spec->group !== null ? $this->runner->grouped($definition, $spec, $user) : null;
        $rows = $grouped === null ? iterator_to_array($this->runner->stream($definition, $spec, $user, $cap), false) : [];
        $totals = $this->runner->totals($definition, $spec, $user);

        return view('reports.print', [
            'definition' => $definition, 'spec' => $spec, 'grouped' => $grouped, 'rows' => $rows, 'headers' => $this->runner->headers($definition, $spec),
            'totals' => $totals, 'cap' => $cap, 'at' => now()->setTimezone((string) config('app.timezone')), 'user' => $user,
            'filters' => $this->describeFilters($definition, $spec),
        ]);
    }

    public function export(Request $request, string $report): StreamedResponse|BinaryFileResponse
    {
        $user = $this->user($request);
        $definition = $this->definition($report, $user);
        abort_unless($this->runner->canExport($user, $definition), 403);

        $format = $request->query('format') === 'xlsx' ? 'xlsx' : 'csv';
        $spec = $this->spec($definition, $request);
        $limit = (int) config('assets.export_limit');
        $total = $this->runner->totals($definition, $spec, $user)['count'];
        $name = 'report-'.$definition->key().'-'.now()->format('Y-m-d');

        $this->audit->record('report.exported', ['subject_type' => 'report', 'after' => [
            'report' => $definition->key(), 'format' => $format, 'rows' => min($total, $limit), 'spec' => $spec->toArray(),
        ]]);

        $headers = $this->runner->headers($definition, $spec);
        $rows = fn () => $this->runner->stream($definition, $spec, $user, $limit);

        if ($format === 'xlsx') {
            $path = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';
            XlsxWriter::write($path, $definition->label(), $headers, $rows());

            return response()->download($path, $name.'.xlsx', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
        }

        return response()->streamDownload(function () use ($headers, $rows): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_map(fn ($h) => XlsxWriter::guard((string) $h), $headers));

            foreach ($rows() as $cells) {
                fputcsv($out, array_map(fn ($c) => XlsxWriter::guard((string) $c), $cells));
            }

            fclose($out);
        }, $name.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** A saved report opens in the builder with its choices. A stored choice the report no longer offers is refused there, never trusted. */
    public function saved(Request $request, SavedReport $saved): RedirectResponse
    {
        Gate::authorize('view', $saved);

        return redirect()->route('reports.show', ['report' => $saved->report_key] + array_filter($saved->spec, fn ($v) => $v !== null && $v !== [] && $v !== ''));
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function definition(string $key, User $user): ReportDefinition
    {
        $definition = $this->catalogue->find($key);
        abort_if($definition === null, 404);
        // A report that exists but is not for this role answers 403, like every other door; the list already shows only what the role may run.
        abort_unless($this->runner->canRun($user, $definition), 403);

        return $definition;
    }

    private function can(User $user, Permission $permission): bool
    {
        return $this->access->can($user, $permission);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        return $request->only(['columns', 'filters', 'sort', 'direction', 'group']);
    }

    private function spec(ReportDefinition $definition, Request $request): ReportSpec
    {
        try {
            return ReportSpec::fromInput($definition, $this->input($request));
        } catch (InvalidReportSpec $e) {
            abort(422, $e->getMessage());
        }
    }

    /** @return list<string> the filters in words, for a printed page */
    private function describeFilters(ReportDefinition $definition, ReportSpec $spec): array
    {
        $out = [];

        foreach ($spec->filters as $key => $value) {
            $filter = $definition->filter($key);

            if ($filter === null) {
                continue;
            }

            $out[] = $filter->label.($filter->kind === 'flag' ? '' : ': '.($filter->options[$value] ?? $value));
        }

        return $out;
    }
}
