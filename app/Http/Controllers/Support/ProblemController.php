<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Enums\ProblemStatus;
use App\Enums\SupportKind;
use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Models\Problem;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Support\Problems;
use App\Services\Support\SupportLines;
use App\Services\Support\SupportRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Problems and known errors (spec section 23). */
class ProblemController extends Controller
{
    public function __construct(private readonly Problems $problems, private readonly SupportLines $lines) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Problem::class);
        $filter = (string) $request->query('status', 'open');
        $problems = Problem::query()->withCount('calls')->with('owner:id,name')
            ->when($filter === 'open', fn ($q) => $q->whereIn('status', ['open', 'investigating', 'known_error']))->when($filter === 'known', fn ($q) => $q->where('status', 'known_error'))->when($filter === 'finished', fn ($q) => $q->whereIn('status', ['resolved', 'closed']))
            ->orderByDesc('id')->paginate((int) config('assets.per_page'))->withQueryString();

        return view('support.problems.index', ['problems' => $problems, 'status' => in_array($filter, ['open', 'known', 'finished', 'all'], true) ? $filter : 'open', 'canManage' => $request->user()->can('manage', Problem::class)]);
    }

    public function show(Request $request, Problem $problem): View
    {
        Gate::authorize('view', $problem);
        $problem->load(['owner:id,name', 'creator:id,name']);
        $manage = $request->user()->can('manage', $problem);

        return view('support.problems.show', [
            'problem' => $problem, 'calls' => $problem->calls()->with(['requester:id,name'])->orderBy('id')->get(), 'history' => AuditEntry::query()->where('subject_type', 'problem')->where('subject_id', $problem->getKey())->with('actor:id,name')->orderBy('id')->get(),
            'manage' => $manage && $problem->status !== ProblemStatus::Closed, 'next' => $manage ? $problem->status->transitions() : [],
            'owners' => $manage ? User::query()->whereIn('id', $this->lines->assignable(1)->pluck('id'))->orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', Problem::class);
        $data = $request->validate(['title' => ['required', 'string', 'max:200'], 'statement' => ['required', 'string', 'max:5000'], 'impact' => ['nullable', 'string', 'max:2000'], 'calls' => ['nullable', 'string', 'max:500']]);
        $references = collect(preg_split('/[\s,;]+/', (string) ($data['calls'] ?? '')) ?: [])->map(fn ($r) => strtoupper(trim((string) $r)))->filter()->unique()->take(50)->values();
        $found = $references->isEmpty() ? collect() : SupportCall::query()->whereIn('reference', $references)->get(['id', 'reference']);

        if ($found->count() !== $references->count()) {
            return back()->withInput()->withErrors(['calls' => 'These calls were not found: '.$references->diff($found->pluck('reference'))->implode(', ').'.']);
        }

        try {
            $problem = $this->problems->create($request->user(), $data['title'], $data['statement'], $data['impact'] ?? null, $found->pluck('id')->all());
        } catch (SupportRefused $e) {
            return back()->withInput()->withErrors(['problem' => $e->getMessage()]);
        }

        return redirect()->route('problems.show', $problem)->with('status', "Raised as {$problem->reference}.");
    }

    public function update(Request $request, Problem $problem): RedirectResponse
    {
        Gate::authorize('manage', $problem);
        $data = $request->validate(['impact' => ['nullable', 'string', 'max:2000'], 'root_cause' => ['nullable', 'string', 'max:5000'], 'workaround' => ['nullable', 'string', 'max:5000'], 'permanent_fix' => ['nullable', 'string', 'max:5000'], 'preventative_action' => ['nullable', 'string', 'max:5000'], 'resolution' => ['nullable', 'string', 'max:5000']]);

        return $this->run(fn () => $this->problems->write($problem, $request->user(), $data), $problem, 'Saved.');
    }

    public function status(Request $request, Problem $problem): RedirectResponse
    {
        Gate::authorize('manage', $problem);
        $data = $request->validate(['status' => ['required', Rule::enum(ProblemStatus::class)]]);

        return $this->run(fn () => $this->problems->transition($problem, $request->user(), ProblemStatus::from($data['status'])), $problem, 'Status changed.');
    }

    public function owner(Request $request, Problem $problem): RedirectResponse
    {
        Gate::authorize('manage', $problem);
        $data = $request->validate(['owner_id' => ['required', 'integer']]);
        $owner = $this->lines->assignable(1)->firstWhere('id', (int) $data['owner_id']);

        if (! $owner instanceof User) {
            return back()->withErrors(['owner_id' => 'That person cannot own a problem.']);
        }

        return $this->run(fn () => $this->problems->owner($problem, $request->user(), $owner), $problem, 'Owner changed.');
    }

    public function link(Request $request, Problem $problem): RedirectResponse
    {
        Gate::authorize('manage', $problem);
        $data = $request->validate(['reference' => ['required', 'string', 'max:20']]);
        $call = SupportCall::query()->where('reference', strtoupper(trim($data['reference'])))->where('kind', SupportKind::Incident->value)->first();

        if ($call === null) {
            return back()->withErrors(['reference' => 'There is no incident call with that reference.']);
        }

        return $this->run(fn () => $this->problems->link($problem, $call, $request->user()), $problem, 'Linked.');
    }

    public function unlink(Request $request, Problem $problem, SupportCall $call): RedirectResponse
    {
        Gate::authorize('manage', $problem);
        $this->problems->unlink($problem, $call, $request->user());

        return redirect()->route('problems.show', $problem)->with('status', 'Removed.');
    }

    /** @param  callable(): mixed  $action */
    private function run(callable $action, Problem $problem, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (SupportRefused $e) {
            return redirect()->route('problems.show', $problem)->withErrors(['problem' => $e->getMessage()]);
        }

        return redirect()->route('problems.show', $problem)->with('status', $done);
    }
}
