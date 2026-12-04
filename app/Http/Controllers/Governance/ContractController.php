<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Enums\ContractMetric;
use App\Models\AuditEntry;
use App\Models\SlaContract;
use App\Models\SlaPolicy;
use App\Services\Governance\Contracts;
use App\Services\Support\SupportDefaults;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** SLA contract management (spec section 37). */
class ContractController extends GovernanceController
{
    public function __construct(private readonly Contracts $contracts, private readonly SupportDefaults $support) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', SlaContract::class);
        $this->contracts->expireOverdue();
        $show = (string) $request->query('show', 'active');
        $show = in_array($show, ['active', 'draft', 'ended', 'all'], true) ? $show : 'active';

        $contracts = SlaContract::query()->with('manager:id,name')
            ->when($show === 'active', fn ($q) => $q->where('status', 'active'))->when($show === 'draft', fn ($q) => $q->where('status', 'draft'))->when($show === 'ended', fn ($q) => $q->whereIn('status', ['expired', 'terminated']))
            ->orderBy('ends_on')->paginate((int) config('assets.per_page'))->withQueryString();

        $this->support->ensure();

        return view('governance.contracts.index', ['contracts' => $contracts, 'show' => $show, 'renewals' => $this->contracts->renewalsDue(), 'canManage' => $request->user()->can('manage', SlaContract::class), 'policies' => SlaPolicy::query()->orderBy('name')->get(['id', 'name'])]);
    }

    public function show(Request $request, SlaContract $contract): View
    {
        Gate::authorize('view', $contract);
        $contract->load(['manager:id,name', 'policy:id,name']);
        $levels = $contract->levels()->get()->keyBy(fn ($l) => $l->metric->value);
        $this->support->ensure();

        return view('governance.contracts.show', [
            'contract' => $contract, 'levels' => $levels, 'metrics' => ContractMetric::cases(), 'manage' => $request->user()->can('manage', SlaContract::class) && in_array($contract->status->value, ['draft', 'active'], true),
            'policies' => SlaPolicy::query()->orderBy('name')->get(['id', 'name']), 'history' => AuditEntry::query()->where('subject_type', 'sla_contract')->where('subject_id', $contract->getKey())->with('actor:id,name')->orderBy('id')->get(), 'tz' => $this->timezone(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage', SlaContract::class);
        $contract = null;
        $response = $this->run(function () use ($request, &$contract): void {
            $contract = $this->contracts->create($request->user(), $this->validated($request));
        }, 'Saved.');

        return $contract === null ? $response : redirect()->route('contracts.show', $contract)->with('status', "Recorded as {$contract->reference}. Set its service levels, then activate it.");
    }

    public function update(Request $request, SlaContract $contract): RedirectResponse
    {
        Gate::authorize('manage', SlaContract::class);

        return $this->run(fn () => $this->contracts->update($contract, $request->user(), $this->validated($request)), 'Saved.');
    }

    public function levels(Request $request, SlaContract $contract): RedirectResponse
    {
        Gate::authorize('manage', SlaContract::class);
        $data = $request->validate(['levels' => ['nullable', 'array'], 'levels.*.target' => ['nullable', 'numeric', 'between:0,100'], 'levels.*.credit' => ['nullable', 'numeric', 'between:0,100'], 'levels.*.cap' => ['nullable', 'numeric', 'between:0,100']]);

        return $this->run(fn () => $this->contracts->setLevels($contract, $request->user(), $data['levels'] ?? []), 'Service levels saved.');
    }

    public function activate(Request $request, SlaContract $contract): RedirectResponse
    {
        Gate::authorize('manage', SlaContract::class);

        return $this->run(fn () => $this->contracts->activate($contract, $request->user()), 'The contract is active.');
    }

    public function terminate(Request $request, SlaContract $contract): RedirectResponse
    {
        Gate::authorize('manage', SlaContract::class);
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        return $this->run(fn () => $this->contracts->terminate($contract, $request->user(), $data['reason']), 'The contract has ended.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'vendor' => ['required', 'string', 'max:160'], 'title' => ['required', 'string', 'max:200'], 'description' => ['nullable', 'string', 'max:3000'], 'starts_on' => ['required', 'date'], 'ends_on' => ['required', 'date'],
            'renewal_notice_days' => ['nullable', 'integer', 'between:0,365'], 'monthly_fee' => ['nullable', 'string', 'max:20'], 'sla_policy_id' => ['nullable', 'integer'],
        ]);
    }
}
