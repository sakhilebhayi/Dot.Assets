<?php

namespace Tests\Concerns;

use App\Enums\ChangeType;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\User;
use App\Services\Governance\ChangeRequests;
use Carbon\CarbonImmutable;

/** P7: the support company plus the people who decide changes, and a complete change ready to be submitted. */
trait BuildsGovernance
{
    use BuildsSupport;

    protected User $assetManager;

    protected User $financeManager;

    protected User $secondExecutive;

    protected function setUpGovernance(): void
    {
        $this->setUpSupport();
        $this->assetManager = $this->member($this->team, Role::AssetManager);
        $this->financeManager = $this->member($this->team, Role::FinanceManager);
        $this->secondExecutive = $this->member($this->team, Role::Executive);
    }

    protected function tearDownGovernance(): void
    {
        $this->tearDownSupport();
    }

    protected function asset(string $description = 'Core switch'): Asset
    {
        return $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => $description]);
    }

    /**
     * A change that has everything a submission needs.
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function change(?User $by = null, ?Asset $asset = null, array $overrides = [], ChangeType $type = ChangeType::Normal): ChangeRequest
    {
        $asset ??= $this->asset();
        $start = CarbonImmutable::parse('2026-12-12 20:00', 'Africa/Johannesburg');

        return $this->inOrg(fn () => app(ChangeRequests::class)->create($by ?? $this->engineer, array_merge([
            'title' => 'Replace the core switch', 'description' => 'Swap the failing switch.', 'type' => $type, 'risk' => 2, 'impact' => 2,
            'risk_assessment' => 'Short outage.', 'impact_assessment' => 'Head office offline for an hour.', 'backout_plan' => 'Put the old switch back.', 'test_plan' => 'Ping everything.',
            'window_start' => $start, 'window_end' => $start->addHours(2),
        ], $overrides), [(int) $asset->id]));
    }

    /** An approved normal change (two different approvers). */
    protected function approvedChange(?Asset $asset = null, array $overrides = []): ChangeRequest
    {
        $change = $this->change($this->engineer, $asset, $overrides);

        return $this->inOrg(function () use ($change) {
            $service = app(ChangeRequests::class);
            $service->submit($change, $this->engineer);
            $service->decide($change->refresh(), $this->executive, true, null);

            return $service->decide($change->refresh(), $this->financeManager, true, null);
        });
    }
}
