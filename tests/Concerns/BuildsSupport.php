<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\RoleAssignment;
use App\Models\SupportCall;
use App\Models\Team;
use App\Models\User;
use App\Services\Support\SupportCalls;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/** P6: a company with an administrator and one person for each support role, a requester, an auditor and an executive. */
trait BuildsSupport
{
    use BuildsRegister;

    protected Team $team;

    protected User $admin;

    protected User $requester;

    protected User $other;

    protected User $desk;

    protected User $consultant;

    protected User $engineer;

    protected User $auditor;

    protected User $executive;

    protected function setUpSupport(): void
    {
        [$this->team, $owner] = $this->company();
        CurrentOrganisation::run($this->team->id, fn () => RoleAssignment::query()->create(['user_id' => $owner->id, 'role' => Role::SystemAdministrator]));
        $this->requester = $this->member($this->team, Role::ReadOnly);
        $this->other = $this->member($this->team, Role::ReadOnly);
        $this->desk = $this->member($this->team, Role::ServiceDesk);
        $this->consultant = $this->member($this->team, Role::ServiceConsultant);
        $this->engineer = $this->member($this->team, Role::ServiceEngineer);
        $this->auditor = $this->member($this->team, Role::Auditor);
        $this->executive = $this->member($this->team, Role::Executive);
        $this->admin = $owner->fresh();
        // Monday 7 December 2026, 10:00 in Johannesburg, a working day with no holiday.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 10:00', 'Africa/Johannesburg'));
        Carbon::setTestNow(CarbonImmutable::parse('2026-12-07 10:00', 'Africa/Johannesburg'));
    }

    protected function tearDownSupport(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        $this->tearDownRegister();
    }

    /** Run code as the organisation (a service called outside a request has no signed-in person). */
    protected function inOrg(callable $work, ?Team $team = null): mixed
    {
        return CurrentOrganisation::run(($team ?? $this->team)->id, $work);
    }

    /** @param array<string, mixed> $overrides */
    protected function logCall(?User $by = null, array $overrides = []): SupportCall
    {
        return $this->inOrg(fn () => app(SupportCalls::class)->create($by ?? $this->requester, array_merge([
            'kind' => 'incident', 'category' => 'hardware', 'title' => 'Printer jam', 'description' => 'It is jammed again.', 'impact' => 2, 'urgency' => 2,
        ], $overrides)));
    }

    protected function at(string $when): void
    {
        $t = CarbonImmutable::parse($when, 'Africa/Johannesburg');
        CarbonImmutable::setTestNow($t);
        Carbon::setTestNow($t);
    }
}
