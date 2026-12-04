<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Enums\TimesheetActivity;
use App\Enums\TimesheetStatus;
use App\Models\SlaContract;
use App\Models\Timesheet;
use App\Models\TimesheetEntry;
use App\Services\Audit\AuditLog;
use App\Services\Governance\GovernanceDefaults;
use App\Services\Governance\Timesheets;
use App\Services\Governance\Utilisation;
use App\Services\Register\AssetRegister;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Timesheets and utilisation (spec section 38). */
class TimesheetController extends GovernanceController
{
    public function __construct(private readonly Timesheets $sheets, private readonly Utilisation $utilisation) {}

    /** My week: one sheet per person per week. */
    public function mine(Request $request): View
    {
        $user = $request->user();
        $week = $this->week($request);
        $sheet = $this->sheets->forWeek($user, $week);

        return $this->sheetView($request, $sheet, true, $week);
    }

    public function show(Request $request, Timesheet $sheet): View
    {
        Gate::authorize('view', $sheet);

        return $this->sheetView($request, $sheet, $sheet->user_id === $request->user()->getKey(), CarbonImmutable::parse($sheet->week_start->toDateString()));
    }

    public function team(Request $request): View
    {
        $tz = $this->timezone();
        $to = CarbonImmutable::now($tz)->startOfDay();
        $from = $this->parseDay($request->query('from')) ?? $to->subWeeks(7);
        $to = $this->parseDay($request->query('to')) ?? $to;

        if ($to->lessThan($from) || $from->diffInWeeks($to) > 52) {
            $from = $to->subWeeks(7);
        }

        $sheets = Timesheet::query()->with('owner:id,name')->whereBetween('week_start', [Timesheets::weekStart($from)->toDateString(), Timesheets::weekStart($to)->toDateString()])->orderByDesc('week_start')->orderBy('user_id')->paginate(30)->withQueryString();

        return view('governance.timesheets.team', [
            'utilisation' => $this->utilisation->forPeriod($from, $to), 'sheets' => $sheets, 'from' => $from, 'to' => $to, 'contracts' => SlaContract::query()->pluck('title', 'id'),
            'activities' => TimesheetActivity::cases(), 'canExport' => $request->user()->can('export', Timesheet::class),
        ]);
    }

    public function approvals(Request $request): View
    {
        Gate::authorize('approve', Timesheet::class);

        return view('governance.timesheets.approvals', ['sheets' => Timesheet::query()->with('owner:id,name')->where('status', TimesheetStatus::Submitted->value)->orderBy('submitted_at')->paginate(30), 'me' => $request->user()->getKey()]);
    }

    public function addEntry(Request $request, Timesheet $sheet): RedirectResponse
    {
        Gate::authorize('keep', $sheet);
        $data = $request->validate([
            'work_date' => ['required', 'date'], 'hours' => ['nullable', 'integer', 'between:0,24'], 'minutes' => ['nullable', 'integer', 'between:0,59'],
            'activity' => ['required', Rule::enum(TimesheetActivity::class)], 'sla_contract_id' => ['nullable', 'integer'], 'call' => ['nullable', 'string', 'max:20'], 'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $total = ((int) ($data['hours'] ?? 0)) * 60 + (int) ($data['minutes'] ?? 0);

        return $this->run(fn () => $this->sheets->addEntry($sheet, $request->user(), $data['work_date'], $total, TimesheetActivity::from($data['activity']), ! empty($data['sla_contract_id']) ? (int) $data['sla_contract_id'] : null, $data['call'] ?? null, $data['notes'] ?? null), 'Added.');
    }

    public function removeEntry(Request $request, Timesheet $sheet, TimesheetEntry $entry): RedirectResponse
    {
        Gate::authorize('keep', $sheet);

        return $this->run(fn () => $this->sheets->removeEntry($sheet, $request->user(), $entry), 'Removed.');
    }

    public function submit(Request $request, Timesheet $sheet): RedirectResponse
    {
        Gate::authorize('keep', $sheet);

        return $this->run(fn () => $this->sheets->submit($sheet, $request->user()), 'Submitted for approval.');
    }

    public function decide(Request $request, Timesheet $sheet): RedirectResponse
    {
        Gate::authorize('approve', Timesheet::class);
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'string', 'max:1000']]);

        return $this->run(fn () => $this->sheets->decide($sheet, $request->user(), $data['decision'] === 'approve', $data['note'] ?? null), $data['decision'] === 'approve' ? 'Approved and locked.' : 'Sent back.');
    }

    public function export(Request $request, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('export', Timesheet::class);
        $audit->record('timesheet.exported', ['subject_type' => 'timesheet_register', 'after' => ['from' => (string) $request->query('from', ''), 'to' => (string) $request->query('to', '')]]);
        $limit = (int) config('assets.export_limit');
        $from = $this->parseDay($request->query('from'));
        $to = $this->parseDay($request->query('to'));

        return response()->streamDownload(function () use ($register, $limit, $from, $to): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Week starting', 'Person', 'Day', 'Activity', 'Minutes', 'Contract', 'Call', 'Notes', 'Sheet status']);
            $written = 0;

            $query = TimesheetEntry::query()->join('timesheets', 'timesheets.id', '=', 'timesheet_entries.timesheet_id')->join('users', 'users.id', '=', 'timesheets.user_id')
                ->leftJoin('sla_contracts', 'sla_contracts.id', '=', 'timesheet_entries.sla_contract_id')->leftJoin('support_calls', 'support_calls.id', '=', 'timesheet_entries.support_call_id')
                ->where('timesheets.organisation_id', CurrentOrganisation::id())
                ->when($from !== null, fn ($q) => $q->where('timesheet_entries.work_date', '>=', $from->toDateString()))->when($to !== null, fn ($q) => $q->where('timesheet_entries.work_date', '<=', $to->toDateString()))
                ->orderBy('timesheets.week_start')->orderBy('users.name')->orderBy('timesheet_entries.work_date')
                ->select(['timesheets.week_start', 'users.name as person', 'timesheet_entries.work_date', 'timesheet_entries.activity', 'timesheet_entries.minutes', 'sla_contracts.reference as contract', 'support_calls.reference as call', 'timesheet_entries.notes', 'timesheets.status as sheet_status']);

            foreach ($query->toBase()->lazy(500) as $r) {
                if ($written++ >= $limit) {
                    break;
                }

                fputcsv($out, array_map([$register, 'guard'], [(string) $r->week_start, (string) $r->person, (string) $r->work_date, TimesheetActivity::from($r->activity)->label(), (string) $r->minutes, (string) $r->contract, (string) $r->call, (string) $r->notes, TimesheetStatus::from($r->sheet_status)->label()]));
            }

            fclose($out);
        }, 'timesheets-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function sheetView(Request $request, Timesheet $sheet, bool $own, CarbonImmutable $week): View
    {
        $sheet->load('owner:id,name', 'decider:id,name');
        $monday = CarbonImmutable::parse($sheet->week_start->toDateString());
        $entries = $sheet->entries()->with(['contract:id,reference,title', 'call:id,reference'])->orderBy('work_date')->orderBy('id')->get();

        return view('governance.timesheets.sheet', [
            'sheet' => $sheet, 'own' => $own, 'entries' => $entries, 'days' => collect(range(0, 6))->map(fn (int $i) => $monday->addDays($i)), 'activities' => TimesheetActivity::cases(),
            'contracts' => $request->user()->can('viewAny', SlaContract::class) ? SlaContract::query()->whereIn('status', ['active', 'draft'])->orderBy('reference')->get(['id', 'reference', 'title']) : collect(), 'editable' => $own && $sheet->status->isEditable() && $request->user()->can('keep', $sheet),
            'previous' => $monday->subWeek()->toDateString(), 'next' => $monday->addWeek()->toDateString(), 'capacity' => app(GovernanceDefaults::class)->settings()->weekly_capacity_minutes,
        ]);
    }

    private function week(Request $request): CarbonImmutable
    {
        return Timesheets::weekStart($this->parseDay($request->query('week')) ?? CarbonImmutable::now($this->timezone())->startOfDay());
    }

    private function parseDay(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
