<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Enums\ChangeStatus;
use App\Enums\DefectStatus;
use App\Enums\ReleaseStatus;
use App\Enums\UatResult;
use App\Models\AuditEntry;
use App\Models\ChangeRequest;
use App\Models\Defect;
use App\Models\RegisterDocument;
use App\Models\Release;
use App\Models\RoleAssignment;
use App\Models\UatCase;
use App\Models\UatExecution;
use App\Models\User;
use App\Services\Governance\GovernanceRefused;
use App\Services\Governance\Releases;
use App\Services\Media\RegisterDocuments;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Releases, user acceptance testing, defects and the release calendar (spec section 25). */
class ReleaseController extends GovernanceController
{
    public function __construct(private readonly Releases $releases, private readonly RegisterDocuments $documents) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Release::class);
        $show = (string) $request->query('show', 'open');
        $show = in_array($show, ['open', 'finished', 'all'], true) ? $show : 'open';

        $releases = Release::query()->with('manager:id,name')->withCount(['changes', 'cases'])
            ->when($show === 'open', fn ($q) => $q->whereNotIn('status', ['deployed', 'cancelled']))->when($show === 'finished', fn ($q) => $q->whereIn('status', ['deployed', 'cancelled']))
            ->orderByDesc('id')->paginate((int) config('assets.per_page'))->withQueryString();

        return view('governance.releases.index', ['releases' => $releases, 'show' => $show, 'canManage' => $request->user()->can('manage', Release::class)]);
    }

    public function show(Request $request, Release $release): View
    {
        Gate::authorize('view', $release);
        $user = $request->user();
        $release->load(['manager:id,name', 'uatSigner:id,name', 'deploymentApprover:id,name']);
        $cases = $release->cases()->with('assignee:id,name')->orderBy('number')->get();
        $latest = $this->latestRuns($cases);
        $gate = $this->releases->gate($release);
        $open = $release->status->isOpen();

        return view('governance.releases.show', [
            'release' => $release, 'gate' => $gate, 'cases' => $cases, 'latest' => $latest, 'changes' => $release->changes()->with('requester:id,name')->orderBy('id')->get()->filter(fn (ChangeRequest $c) => Gate::forUser($user)->allows('view', $c))->values(),
            'defects' => $release->defects()->with(['reporter:id,name', 'call'])->orderBy('id')->get()->each(function (Defect $d) use ($user): void {
                // A defect points at a call; the reference is shown only to someone who may see that call.
                if ($d->call !== null && ! Gate::forUser($user)->allows('view', $d->call)) {
                    $d->setRelation('call', null);
                }
            }),
            'available' => $release->status->isOpen() ? ChangeRequest::query()->whereNull('release_id')->whereNotIn('status', ['rejected', 'cancelled', 'closed', 'draft'])->orderBy('reference')->limit(100)->get(['id', 'reference', 'title', 'status', 'requester_id'])->filter(fn (ChangeRequest $c) => Gate::forUser($user)->allows('view', $c))->values() : collect(),
            'testers' => $open ? User::query()->whereIn('id', RoleAssignment::query()->select('user_id'))->orderBy('name')->get(['id', 'name']) : collect(),
            'history' => AuditEntry::query()->where('subject_type', 'release')->where('subject_id', $release->getKey())->with('actor:id,name')->orderBy('id')->get(),
            'manage' => $open && $user->can('manage', Release::class), 'test' => $release->status === ReleaseStatus::InUat && $user->can('test', Release::class),
            'canSignoff' => $user->can('signoff', Release::class), 'canDeploy' => $user->can('deploy', Release::class), 'tz' => $this->timezone(),
            'documents' => RegisterDocument::query()->where('subject_type', 'uat_execution')->whereIn('subject_id', $latest->pluck('id'))->get()->groupBy('subject_id'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Release::class);
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'version' => ['nullable', 'string', 'max:40'], 'description' => ['nullable', 'string', 'max:5000'], 'planned_on' => ['nullable', 'date']]);

        try {
            $release = $this->releases->create($request->user(), $data['name'], $data['version'] ?? null, $data['description'] ?? null, $data['planned_on'] ?? null);
        } catch (GovernanceRefused $e) {
            return back()->withInput()->withErrors(['governance' => $e->getMessage()]);
        }

        return redirect()->route('releases.show', $release)->with('status', "Planned as {$release->reference}.");
    }

    public function update(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('manage', Release::class);
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'version' => ['nullable', 'string', 'max:40'], 'description' => ['nullable', 'string', 'max:5000'], 'planned_on' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:5000']]);

        return $this->run(fn () => $this->releases->update($release, $request->user(), $data['name'], $data['version'] ?? null, $data['description'] ?? null, $data['planned_on'] ?? null, $data['notes'] ?? null), 'Saved.');
    }

    public function attach(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('manage', Release::class);
        $data = $request->validate(['change' => ['required', 'integer']]);
        $change = ChangeRequest::query()->find($data['change']);

        if ($change === null || ! Gate::forUser($request->user())->allows('view', $change)) {
            return back()->withErrors(['governance' => 'That change was not found.']);
        }

        return $this->run(fn () => $this->releases->attach($release, $change, $request->user()), "{$change->reference} added to the release.");
    }

    public function detach(Request $request, Release $release, ChangeRequest $change): RedirectResponse
    {
        Gate::authorize('manage', Release::class);

        return $this->run(fn () => $this->releases->detach($release, $change, $request->user()), "{$change->reference} taken out of the release.");
    }

    public function addCase(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('manage', Release::class);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'steps' => ['required', 'string', 'max:5000'], 'expected' => ['required', 'string', 'max:2000'], 'required' => ['nullable', 'boolean'], 'assigned_to' => ['nullable', 'integer']]);
        $assignee = ! empty($data['assigned_to']) ? User::query()->find($data['assigned_to']) : null;

        return $this->run(fn () => $this->releases->addCase($release, $request->user(), $data['title'], $data['steps'], $data['expected'], (bool) ($data['required'] ?? false), $assignee), 'Test added.');
    }

    public function runCase(Request $request, UatCase $case): RedirectResponse
    {
        Gate::authorize('test', Release::class);
        $data = $request->validate(['result' => ['required', Rule::enum(UatResult::class)], 'notes' => ['nullable', 'string', 'max:3000'], 'evidence' => ['nullable', 'file']]);

        return $this->run(fn () => $this->releases->run($case, $request->user(), UatResult::from($data['result']), $data['notes'] ?? null, $request->file('evidence')), 'Result recorded.');
    }

    public function defect(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('test', Release::class);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:3000'], 'severity' => ['required', 'integer', 'between:1,4'], 'call' => ['nullable', 'string', 'max:20'], 'execution' => ['nullable', 'integer']]);
        $run = ! empty($data['execution']) ? UatExecution::query()->find($data['execution']) : null;

        return $this->run(fn () => $this->releases->logDefect($release, $request->user(), $data['title'], $data['description'] ?? null, (int) $data['severity'], $run, $data['call'] ?? null), 'Defect logged.');
    }

    public function defectStatus(Request $request, Defect $defect): RedirectResponse
    {
        Gate::authorize('test', Release::class);
        $data = $request->validate(['status' => ['required', Rule::enum(DefectStatus::class)]]);
        $status = DefectStatus::from($data['status']);

        if ($status === DefectStatus::Accepted) {
            Gate::authorize('signoff', Release::class);
        }

        return $this->run(fn () => $this->releases->setDefect($defect, $request->user(), $status), 'Defect updated.');
    }

    public function transition(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('manage', Release::class);
        $data = $request->validate(['to' => ['required', Rule::in(['in_uat', 'ready', 'planned', 'cancelled'])]]);

        return $this->run(fn () => $this->releases->transition($release, $request->user(), ReleaseStatus::from($data['to'])), 'Saved.');
    }

    public function signoff(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('signoff', Release::class);

        return $this->run(fn () => $this->releases->signOff($release, $request->user()), 'The testing is signed off.');
    }

    public function approve(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('deploy', Release::class);

        return $this->run(fn () => $this->releases->transition($release, $request->user(), ReleaseStatus::Approved), 'Approved for deployment.');
    }

    public function deployed(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('deploy', Release::class);

        return $this->run(fn () => $this->releases->transition($release, $request->user(), ReleaseStatus::Deployed), 'Marked as deployed.');
    }

    public function reopen(Request $request, Release $release): RedirectResponse
    {
        Gate::authorize('manage', Release::class);

        return $this->run(fn () => $this->releases->transition($release, $request->user(), ReleaseStatus::InUat), 'Back in user testing.');
    }

    public function document(RegisterDocument $document): Response
    {
        abort_unless($document->subject_type === 'uat_execution', 404);
        $run = UatExecution::query()->findOrFail($document->subject_id);
        $case = UatCase::query()->findOrFail($run->uat_case_id);
        Gate::authorize('view', Release::query()->findOrFail($case->release_id));

        $bytes = $this->documents->contents($document);
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => $document->mime, 'Content-Disposition' => 'attachment; filename="'.addcslashes($document->original_name, '"\\').'"', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    /** One month: what is planned to go live and the windows of the changes that touch the service, so two things on the same day are seen together. */
    public function calendar(Request $request): View
    {
        Gate::authorize('viewAny', Release::class);
        $tz = $this->timezone();
        $month = (string) $request->query('month', CarbonImmutable::now($tz)->format('Y-m'));
        $first = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? CarbonImmutable::createFromFormat('!Y-m', $month, $tz) : CarbonImmutable::now($tz)->startOfMonth();
        $first = $first->startOfMonth();
        $last = $first->addMonth();

        $changes = ChangeRequest::query()->whereNotNull('window_start')->whereIn('status', array_map(fn (ChangeStatus $s) => $s->value, array_filter(ChangeStatus::cases(), fn (ChangeStatus $s) => $s->holdsWindow() || in_array($s, [ChangeStatus::Implemented, ChangeStatus::Reviewed, ChangeStatus::Closed], true))))
            ->where('window_start', '<', $last->utc())->where('window_end', '>=', $first->utc())->orderBy('window_start')->limit(300)->get();
        $releases = Release::query()->whereNotNull('planned_on')->where('planned_on', '>=', $first->toDateString())->where('planned_on', '<', $last->toDateString())->whereNot('status', ReleaseStatus::Cancelled->value)->orderBy('planned_on')->get();

        $days = [];

        foreach ($changes as $c) {
            $from = max($c->window_start->setTimezone($tz)->startOfDay(), $first);
            $to = min($c->window_end->setTimezone($tz)->startOfDay(), $last->subDay());

            for ($d = $from; $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
                $days[$d->toDateString()]['changes'][] = $c;
            }
        }

        foreach ($releases as $r) {
            $days[$r->planned_on->toDateString()]['releases'][] = $r;
        }

        ksort($days);

        return view('governance.releases.calendar', ['first' => $first, 'days' => $days, 'previous' => $first->subMonth()->format('Y-m'), 'next' => $first->addMonth()->format('Y-m'), 'tz' => $tz]);
    }

    /**
     * @param  Collection<int, UatCase>  $cases
     * @return Collection<int, UatExecution> the newest run of each case, keyed by case
     */
    private function latestRuns($cases): Collection
    {
        if ($cases->isEmpty()) {
            return collect();
        }

        $runs = UatExecution::query()->whereIn('uat_case_id', $cases->pluck('id'))->with('executor:id,name')->orderBy('id')->get();

        return $runs->groupBy('uat_case_id')->map(fn ($group) => $group->last())->filter();
    }
}
