<?php

declare(strict_types=1);

namespace App\Http\Controllers\Verification;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Location;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Models\VerificationRecord;
use App\Policies\VerificationProjectPolicy;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Register\AssetRegister;
use App\Services\Verification\ProjectScope;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationRefused;
use App\Services\Verification\VerificationReport;
use App\Support\CurrentOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectController extends Controller
{
    public function __construct(private readonly VerificationProjects $projects) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', VerificationProject::class);

        $user = $request->user();
        $status = VerificationStatus::tryFrom((string) $request->query('status'));
        $seesAll = app(VerificationProjectPolicy::class)->seesAll($user);

        $projects = VerificationProject::query()
            ->when(! $seesAll, fn ($q) => $q->whereIn('id', fn ($s) => $s->select('project_id')->from('verification_project_verifiers')->where('user_id', $user->getKey())))
            ->when($status, fn ($q) => $q->where('status', $status->value))
            ->withCount(['verifiers', 'records as scans_count' => fn ($q) => $q->where('is_current', true)])
            ->orderByRaw("case status when 'active' then 0 when 'draft' then 1 else 2 end")->orderByDesc('id')
            ->paginate((int) config('assets.per_page'))->withQueryString();

        return view('verification.index', [
            'projects' => $projects, 'status' => $status, 'statuses' => VerificationStatus::cases(), 'canCreate' => Gate::forUser($user)->allows('create', VerificationProject::class), 'seesAll' => $seesAll,
        ]);
    }

    public function create(): View
    {
        Gate::authorize('create', VerificationProject::class);

        return view('verification.form', ['project' => new VerificationProject(['period_start' => now(), 'period_end' => now()->addDays(14)]), 'options' => $this->options()]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', VerificationProject::class);

        $project = $this->projects->create($request->user(), $this->validated($request));

        return redirect()->route('verification.show', $project)->with('status', 'The project is drafted. Name the verifiers and start it when you are ready.');
    }

    public function show(Request $request, VerificationProject $project, VerificationReport $report, ProjectScope $scope): View
    {
        Gate::authorize('view', $project);

        $user = $request->user();
        $type = DiscrepancyType::tryFrom((string) $request->query('type'));
        $state = DiscrepancyStatus::tryFrom((string) $request->query('state'));

        $discrepancies = VerificationDiscrepancy::query()->where('project_id', $project->getKey())
            ->when($type, fn ($q) => $q->where('type', $type->value))->when($state, fn ($q) => $q->where('status', $state->value))
            ->with(['asset:id,asset_number,description', 'record:id,verified_by,verified_at,scanned_code,notes', 'record.verifier:id,name'])
            ->orderByRaw("case status when 'open' then 0 else 1 end")->orderBy('id')->paginate(25, ['*'], 'dpage')->withQueryString();

        $names = $this->names($discrepancies->getCollection()->pluck('detail')->all());

        return view('verification.show', [
            'project' => $project->load(['department:id,name', 'costCentre:id,name', 'location:id,name,parent_id', 'verifiers:id,name,email']),
            'counts' => $report->counts($project), 'discrepancies' => $discrepancies, 'type' => $type, 'state' => $state, 'types' => DiscrepancyType::cases(), 'states' => DiscrepancyStatus::cases(),
            'names' => $names, 'eligible' => Gate::forUser($user)->allows('update', $project) && $project->status !== VerificationStatus::Closed ? $this->projects->eligibleVerifiers() : collect(),
            'can' => [
                'update' => Gate::forUser($user)->allows('update', $project), 'perform' => Gate::forUser($user)->allows('perform', $project),
                'review' => Gate::forUser($user)->allows('review', $project), 'report' => Gate::forUser($user)->allows('report', $project),
            ],
            'recentScans' => VerificationRecord::query()->where('project_id', $project->getKey())->when(! Gate::forUser($user)->allows('report', $project), fn ($q) => $q->where('verified_by', $user->getKey()))
                ->with(['asset:id,asset_number,description', 'verifier:id,name'])->orderByDesc('id')->limit(15)->get(),
            'canClose' => $project->status === VerificationStatus::Active,
            'scopeCount' => $project->status === VerificationStatus::Draft ? $scope->assets($project)->count() : null,
        ]);
    }

    public function edit(VerificationProject $project): View|RedirectResponse
    {
        Gate::authorize('update', $project);

        if ($project->status !== VerificationStatus::Draft) {
            return redirect()->route('verification.show', $project)->with('error', 'Only a draft project can be changed.');
        }

        return view('verification.form', ['project' => $project, 'options' => $this->options()]);
    }

    public function update(Request $request, VerificationProject $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        try {
            $this->projects->update($request->user(), $project, $this->validated($request));
        } catch (VerificationRefused $e) {
            return back()->withErrors(['project' => $e->getMessage()]);
        }

        return redirect()->route('verification.show', $project)->with('status', 'Saved.');
    }

    public function verifiers(Request $request, VerificationProject $project): RedirectResponse
    {
        Gate::authorize('update', $project);
        $data = $request->validate(['verifiers' => ['array'], 'verifiers.*' => ['integer']]);

        try {
            $this->projects->setVerifiers($request->user(), $project, $data['verifiers'] ?? []);
        } catch (VerificationRefused $e) {
            return back()->withErrors(['verifiers' => $e->getMessage()]);
        }

        return back()->with('status', 'The verifiers are saved.');
    }

    public function activate(Request $request, VerificationProject $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        try {
            $this->projects->activate($request->user(), $project);
        } catch (VerificationRefused $e) {
            return back()->withErrors(['project' => $e->getMessage()]);
        }

        return back()->with('status', 'The project is running. The verifiers can open the scan station.');
    }

    public function close(Request $request, VerificationProject $project): RedirectResponse
    {
        Gate::authorize('update', $project);

        try {
            $this->projects->close($request->user(), $project);
        } catch (VerificationRefused $e) {
            return back()->withErrors(['project' => $e->getMessage()]);
        }

        return back()->with('status', 'The project is closed. Every asset nobody scanned is now a discrepancy to decide.');
    }

    public function review(Request $request, VerificationProject $project): RedirectResponse
    {
        Gate::authorize('review', $project);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        try {
            $this->projects->review($request->user(), $project, $data['note'] ?? null);
        } catch (VerificationRefused|ApprovalRefused $e) {
            return back()->withErrors(['review' => $e->getMessage()]);
        }

        return back()->with('status', 'The results are approved.');
    }

    public function report(Request $request, VerificationProject $project, VerificationReport $report): View
    {
        Gate::authorize('report', $project);

        return view('verification.report', ['project' => $project->load(['department:id,name', 'costCentre:id,name', 'location:id,name,parent_id']), 'counts' => $report->counts($project)]);
    }

    public function export(Request $request, VerificationProject $project, VerificationReport $report, AssetRegister $register, AuditLog $audit): StreamedResponse
    {
        Gate::authorize('report', $project);

        $audit->record('verification.report.exported', ['subject' => $project, 'after' => ['project_id' => $project->getKey()]]);

        return response()->streamDownload(function () use ($project, $report, $register): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $report->header());

            foreach ($report->lines($project) as $line) {
                fputcsv($out, array_map(fn ($cell) => $register->guard((string) $cell), $line));
            }

            fclose($out);
        }, 'verification-'.$project->getKey().'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $organisation = (int) CurrentOrganisation::id();
        $pick = fn (string $table) => ['nullable', 'integer', Rule::exists($table, 'id')->where('organisation_id', $organisation)->whereNull('archived_at')];

        return $request->validate([
            'name' => ['required', 'string', 'max:160'], 'description' => ['nullable', 'string', 'max:2000'],
            'period_start' => ['required', 'date'], 'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'department_id' => $pick('departments'), 'cost_centre_id' => $pick('cost_centres'), 'location_id' => $pick('locations'),
        ]);
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'departments' => Department::query()->whereNull('archived_at')->orderBy('name')->pluck('name', 'id')->all(),
            'costCentres' => CostCentre::query()->whereNull('archived_at')->orderBy('code')->get()->mapWithKeys(fn (CostCentre $c) => [$c->id => $c->code.' '.$c->name])->all(),
            'locations' => Location::query()->whereNull('archived_at')->orderBy('name')->get()->mapWithKeys(fn (Location $l) => [$l->id => $l->path()])->sort()->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>|null>  $details
     * @return array{locations: array<int, string>, custodians: array<int, string>}
     */
    private function names(array $details): array
    {
        $locations = [];
        $custodians = [];

        foreach ($details as $detail) {
            foreach (['registered_location_id', 'found_location_id', 'expected_location_id', 'location_id'] as $key) {
                if (isset($detail[$key])) {
                    $locations[] = (int) $detail[$key];
                }
            }

            foreach (['registered_custodian_id', 'found_custodian_id'] as $key) {
                if (isset($detail[$key])) {
                    $custodians[] = (int) $detail[$key];
                }
            }
        }

        return [
            'locations' => Location::query()->whereIn('id', array_unique($locations))->get()->mapWithKeys(fn (Location $l) => [$l->id => $l->path()])->all(),
            'custodians' => Custodian::query()->whereIn('id', array_unique($custodians))->pluck('name', 'id')->all(),
        ];
    }
}
