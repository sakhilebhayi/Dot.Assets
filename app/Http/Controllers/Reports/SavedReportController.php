<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\ReportSchedule;
use App\Models\SavedReport;
use App\Services\Audit\AuditLog;
use App\Services\Reports\InvalidReportSpec;
use App\Services\Reports\ReportCatalogue;
use App\Services\Reports\ReportRunner;
use App\Services\Reports\ReportSpec;
use App\Support\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Saving a report's choices, sharing them with the organisation, and keeping a schedule for them. Only the choices are stored (never SQL), and a schedule is
 * delivered by ReportDelivery (P9) to the person who kept the schedule.
 */
class SavedReportController extends Controller
{
    public function __construct(private readonly ReportCatalogue $catalogue, private readonly ReportRunner $runner, private readonly AuditLog $audit) {}

    public function store(Request $request, string $report): RedirectResponse
    {
        $user = $request->user();
        $definition = $this->catalogue->find($report);
        abort_if($definition === null, 404);
        abort_unless($user !== null && $this->runner->canRun($user, $definition), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('saved_reports', 'name')->where(fn ($q) => $q->where('organisation_id', CurrentOrganisation::id())->where('user_id', $user->id))],
            'shared' => ['nullable', 'boolean'],
        ], ['name.unique' => 'You already have a saved report with that name.']);

        try {
            $spec = ReportSpec::fromInput($definition, $request->only(['columns', 'filters', 'sort', 'direction', 'group']));
        } catch (InvalidReportSpec $e) {
            return back()->withErrors(['name' => $e->getMessage()]);
        }

        $saved = SavedReport::query()->create(['user_id' => $user->id, 'name' => trim($data['name']), 'report_key' => $definition->key(), 'spec' => $spec->toArray(), 'shared' => (bool) ($data['shared'] ?? false)]);
        $this->audit->record('report.saved', ['subject' => $saved, 'after' => ['name' => $saved->name, 'report' => $saved->report_key, 'shared' => $saved->shared]]);

        return redirect()->route('reports.show', ['report' => $definition->key()] + $spec->toQuery())->with('status', 'Report saved.');
    }

    public function share(Request $request, SavedReport $saved): RedirectResponse
    {
        Gate::authorize('manage', $saved);
        $saved->forceFill(['shared' => ! $saved->shared])->save();
        $this->audit->record($saved->shared ? 'report.shared' : 'report.unshared', ['subject' => $saved, 'after' => ['name' => $saved->name]]);

        return back()->with('status', $saved->shared ? 'Now shared with everyone in the organisation who may run it.' : 'No longer shared.');
    }

    public function destroy(Request $request, SavedReport $saved): RedirectResponse
    {
        Gate::authorize('manage', $saved);
        $this->audit->record('report.deleted', ['subject' => $saved, 'after' => ['name' => $saved->name, 'report' => $saved->report_key]]);
        $saved->schedules()->delete();
        $saved->delete();

        return redirect()->route('reports.index')->with('status', 'Saved report removed.');
    }

    public function schedule(Request $request, SavedReport $saved): RedirectResponse
    {
        Gate::authorize('manage', $saved);

        $data = $request->validate([
            'frequency' => ['required', Rule::in(array_keys(ReportSchedule::FREQUENCIES))],
            'format' => ['required', Rule::in(array_keys(ReportSchedule::FORMATS))],
        ]);

        $schedule = ReportSchedule::query()->updateOrCreate(['saved_report_id' => $saved->id, 'created_by' => $request->user()->id], ['frequency' => $data['frequency'], 'format' => $data['format'], 'active' => true]);
        $this->audit->record('report.scheduled', ['subject' => $saved, 'after' => ['frequency' => $schedule->frequency, 'format' => $schedule->format]]);

        return back()->with('status', 'Schedule kept. The report is e-mailed to you, and only to you, while you may still export it. The host sends it when it next runs the scheduled reports.');
    }

    public function unschedule(Request $request, SavedReport $saved): RedirectResponse
    {
        Gate::authorize('manage', $saved);
        $saved->schedules()->where('created_by', $request->user()->id)->delete();
        $this->audit->record('report.unscheduled', ['subject' => $saved]);

        return back()->with('status', 'Schedule removed.');
    }
}
