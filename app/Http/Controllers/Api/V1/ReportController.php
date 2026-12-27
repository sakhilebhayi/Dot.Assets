<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Reports\InvalidReportSpec;
use App\Services\Reports\ReportCatalogue;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportSpec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The report catalogue through the API: the same fixed reports, columns and filters as the screens, cut down by the same roles, 50 rows a page. */
class ReportController extends Controller
{
    public function __construct(private readonly ReportCatalogue $catalogue, private readonly ReportRunner $runner) {}

    public function index(Request $request): JsonResponse
    {
        $out = [];

        foreach ($this->catalogue->availableTo($request->user()) as $section => $reports) {
            foreach ($reports as $report) {
                $out[] = [
                    'key' => $report->key(), 'label' => $report->label(), 'section' => $section, 'description' => $report->description(),
                    'columns' => array_values(array_map(fn ($c) => ['key' => $c->key, 'label' => $c->label, 'type' => $c->type], $report->columns())),
                    'filters' => array_values(array_map(fn ($f) => ['key' => $f->key, 'label' => $f->label, 'kind' => $f->kind], $report->filters())),
                ];
            }
        }

        return response()->json(['data' => $out]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        $report = $this->catalogue->find($key);

        abort_unless($report !== null && $this->runner->canRun($request->user(), $report), 404);

        try {
            $spec = ReportSpec::fromInput($report, $request->query());
        } catch (InvalidReportSpec $e) {
            abort(422, $e->getMessage());
        }

        $page = $this->runner->page($report, $spec, $request->user(), max(1, (int) $request->query('page', 1)));
        $totals = $this->runner->totals($report, $spec, $request->user());

        return response()->json([
            'data' => ['columns' => $spec->columns, 'headers' => $this->runner->headers($report, $spec), 'rows' => $page['rows'], 'totals' => $totals],
            'meta' => ['page' => $page['page'], 'per_page' => ReportRunner::PAGE_SIZE, 'total' => $page['total'], 'last_page' => $page['pages']],
        ]);
    }
}
