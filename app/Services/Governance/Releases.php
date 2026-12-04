<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\DefectStatus;
use App\Enums\ReleaseStatus;
use App\Enums\UatResult;
use App\Models\ChangeRequest;
use App\Models\Defect;
use App\Models\Release;
use App\Models\SupportCall;
use App\Models\UatCase;
use App\Models\UatExecution;
use App\Models\User;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use App\Services\Media\MediaRefused;
use App\Services\Media\RegisterDocuments;
use App\Services\Support\SupportNumbers;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Release and UAT management (spec section 25). A release bundles approved changes, carries the user acceptance tests that must pass and the defects found, and
 * goes live only through the gate (ReleaseGate). Three different people are involved: the release manager, whoever signs the testing off (who also took no
 * part in running it), and whoever approves the deployment. Anything that could change the answer after sign-off (a new defect, a failed re-run, another
 * change) takes the release back into testing and clears the sign-off and the approval.
 */
class Releases
{
    public function __construct(
        private readonly SupportNumbers $numbers, private readonly ReleaseGate $gate, private readonly ApprovalGuard $guard, private readonly RegisterDocuments $documents,
        private readonly AuditLog $audit,
    ) {}

    /** @throws GovernanceRefused */
    public function create(User $actor, string $name, ?string $version, ?string $description, ?string $plannedOn): Release
    {
        $name = trim($name);

        if ($name === '') {
            throw new GovernanceRefused('A release needs a name.');
        }

        return DB::transaction(function () use ($actor, $name, $version, $description, $plannedOn): Release {
            $release = Release::query()->create([
                'reference' => $this->numbers->next(SupportNumbers::RELEASE), 'name' => $name, 'version' => $this->text($version), 'description' => $this->text($description),
                'status' => ReleaseStatus::Planned, 'planned_on' => $plannedOn !== null && $plannedOn !== '' ? $plannedOn : null, 'manager_id' => $actor->getKey(),
            ]);
            $this->audit->record('release.created', ['subject' => $release, 'actor' => $actor, 'after' => ['reference' => $release->reference, 'name' => $name]]);

            return $release;
        });
    }

    /** @throws GovernanceRefused */
    public function update(Release $release, User $actor, string $name, ?string $version, ?string $description, ?string $plannedOn, ?string $notes): Release
    {
        return DB::transaction(function () use ($release, $actor, $name, $version, $description, $plannedOn, $notes): Release {
            $locked = $this->lock($release);
            $this->assertOpen($locked);

            if (trim($name) === '') {
                throw new GovernanceRefused('A release needs a name.');
            }

            $locked->forceFill(['name' => trim($name), 'version' => $this->text($version), 'description' => $this->text($description), 'planned_on' => $plannedOn !== null && $plannedOn !== '' ? $plannedOn : null, 'notes' => $this->text($notes)])->save();
            $this->audit->record('release.updated', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference]]);

            return $locked;
        });
    }

    /** @throws GovernanceRefused */
    public function attach(Release $release, ChangeRequest $change, User $actor): void
    {
        DB::transaction(function () use ($release, $change, $actor): void {
            $locked = $this->lock($release);
            $this->assertOpen($locked);
            $row = ChangeRequest::query()->lockForUpdate()->findOrFail($change->getKey());

            if ($row->release_id === $locked->getKey()) {
                return;
            }

            if ($row->release_id !== null) {
                throw new GovernanceRefused("{$row->reference} is already part of another release.");
            }

            if (in_array($row->status->value, ['rejected', 'cancelled', 'closed'], true)) {
                throw new GovernanceRefused("{$row->reference} is {$row->status->label()} and cannot go in a release.");
            }

            $row->forceFill(['release_id' => $locked->getKey()])->save();
            $this->audit->record('release.change_attached', ['subject' => $locked, 'actor' => $actor, 'after' => ['change' => $row->reference]]);
            $this->backToTesting($locked, $actor, 'a change was added');
        });
    }

    public function detach(Release $release, ChangeRequest $change, User $actor): void
    {
        DB::transaction(function () use ($release, $change, $actor): void {
            $locked = $this->lock($release);
            $this->assertOpen($locked);
            $row = ChangeRequest::query()->lockForUpdate()->findOrFail($change->getKey());

            if ($row->release_id !== $locked->getKey()) {
                return;
            }

            $row->forceFill(['release_id' => null])->save();
            $this->audit->record('release.change_detached', ['subject' => $locked, 'actor' => $actor, 'after' => ['change' => $row->reference]]);
            $this->backToTesting($locked, $actor, 'a change was removed');
        });
    }

    /** @throws GovernanceRefused */
    public function addCase(Release $release, User $actor, string $title, string $steps, string $expected, bool $required, ?User $assignee): UatCase
    {
        if (trim($title) === '' || trim($steps) === '' || trim($expected) === '') {
            throw new GovernanceRefused('A test needs a title, the steps to follow and what should happen.');
        }

        return DB::transaction(function () use ($release, $actor, $title, $steps, $expected, $required, $assignee): UatCase {
            $locked = $this->lock($release);
            $this->assertOpen($locked);

            $case = UatCase::query()->create([
                'release_id' => $locked->getKey(), 'number' => ((int) UatCase::query()->where('release_id', $locked->getKey())->max('number')) + 1,
                'title' => trim($title), 'steps' => trim($steps), 'expected' => trim($expected), 'required' => $required, 'assigned_to' => $assignee?->getKey(),
            ]);
            $this->audit->record('release.case_added', ['subject' => $locked, 'actor' => $actor, 'after' => ['case' => $case->number, 'required' => $required]]);
            $this->backToTesting($locked, $actor, 'a test was added');

            return $case;
        });
    }

    /**
     * Record one run of a test. The release must be in testing. A pass or fail after sign-off cannot happen (the release is no longer in testing).
     *
     * @throws GovernanceRefused
     */
    public function run(UatCase $case, User $actor, UatResult $result, ?string $notes, ?UploadedFile $evidence = null): UatExecution
    {
        return DB::transaction(function () use ($case, $actor, $result, $notes, $evidence): UatExecution {
            $release = $this->lock(Release::query()->findOrFail($case->release_id));

            if ($release->status !== ReleaseStatus::InUat) {
                throw new GovernanceRefused('Tests can only be run while the release is in user testing.');
            }

            if ($result === UatResult::Fail && $this->text($notes) === null) {
                throw new GovernanceRefused('Say what went wrong, so the fault can be fixed.');
            }

            $run = UatExecution::query()->create(['uat_case_id' => $case->getKey(), 'result' => $result, 'executed_by' => $actor->getKey(), 'executed_at' => CarbonImmutable::now(), 'notes' => $this->text($notes)]);

            if ($evidence !== null) {
                try {
                    $this->documents->store($actor, 'uat_execution', $run, $evidence);
                } catch (MediaRefused $e) {
                    throw new GovernanceRefused($e->getMessage());
                }
            }

            $this->audit->record('release.case_run', ['subject' => $release, 'actor' => $actor, 'after' => ['case' => $case->number, 'result' => $result->value]]);

            return $run;
        });
    }

    /** @throws GovernanceRefused */
    public function logDefect(Release $release, User $actor, string $title, ?string $description, int $severity, ?UatExecution $run = null, ?string $callReference = null): Defect
    {
        if (trim($title) === '') {
            throw new GovernanceRefused('A defect needs a title.');
        }

        return DB::transaction(function () use ($release, $actor, $title, $description, $severity, $run, $callReference): Defect {
            $locked = $this->lock($release);

            if (! $locked->status->isOpen()) {
                throw new GovernanceRefused('This release is finished.');
            }

            $call = null;

            if ($callReference !== null && trim($callReference) !== '') {
                $call = SupportCall::query()->where('reference', strtoupper(trim($callReference)))->first() ?? throw new GovernanceRefused("The call {$callReference} was not found.");
            }

            $defect = Defect::query()->create([
                'release_id' => $locked->getKey(), 'uat_execution_id' => $run?->getKey(), 'support_call_id' => $call?->getKey(), 'title' => trim($title), 'description' => $this->text($description),
                'severity' => min(4, max(1, $severity)), 'status' => DefectStatus::Open, 'reported_by' => $actor->getKey(),
            ]);
            $this->audit->record('release.defect_logged', ['subject' => $locked, 'actor' => $actor, 'after' => ['defect' => $defect->getKey(), 'severity' => $defect->severity, 'call' => $call?->reference]]);
            $this->backToTesting($locked, $actor, 'a defect was logged');

            return $defect;
        });
    }

    /** @throws GovernanceRefused */
    public function setDefect(Defect $defect, User $actor, DefectStatus $status): Defect
    {
        return DB::transaction(function () use ($defect, $actor, $status): Defect {
            $locked = Defect::query()->lockForUpdate()->findOrFail($defect->getKey());
            $release = Release::query()->findOrFail($locked->release_id);

            if ($locked->status === $status) {
                return $locked;
            }

            $locked->forceFill(['status' => $status, 'closed_at' => $status->isOpen() ? null : CarbonImmutable::now()])->save();
            $this->audit->record('release.defect_'.$status->value, ['subject' => $release, 'actor' => $actor, 'after' => ['defect' => $locked->getKey()]]);

            if ($status->isOpen()) {
                $this->backToTesting($this->lock($release), $actor, 'a defect was reopened');
            }

            return $locked;
        });
    }

    /** @throws GovernanceRefused */
    public function transition(Release $release, User $actor, ReleaseStatus $next): Release
    {
        return DB::transaction(function () use ($release, $actor, $next): Release {
            $locked = $this->lock($release);

            if (! in_array($next, $locked->status->transitions(), true)) {
                throw new GovernanceRefused('A release that is '.strtolower($locked->status->label()).' cannot become '.strtolower($next->label()).'.');
            }

            if ($next === ReleaseStatus::InUat && ! $locked->cases()->exists()) {
                throw new GovernanceRefused('Write at least one test before the release goes into user testing.');
            }

            if ($next === ReleaseStatus::Ready) {
                $this->assertGate($locked);
            }

            if ($next === ReleaseStatus::Approved) {
                $this->assertGate($locked);

                if ($locked->uat_signed_off_by === null) {
                    throw new GovernanceRefused('The testing has to be signed off before deployment can be approved.');
                }

                $this->different($locked->manager_id, $actor->getKey(), 'release');
                $this->different($locked->uat_signed_off_by, $actor->getKey(), 'testing sign-off');
                $locked->forceFill(['deployment_approved_by' => $actor->getKey(), 'deployment_approved_at' => CarbonImmutable::now()]);
            }

            if ($next === ReleaseStatus::Deployed) {
                $this->assertGate($locked);
                $locked->forceFill(['deployed_at' => CarbonImmutable::now()]);
            }

            if (in_array($next, [ReleaseStatus::InUat, ReleaseStatus::Planned], true)) {
                $locked->forceFill(['uat_signed_off_by' => null, 'uat_signed_off_at' => null, 'deployment_approved_by' => null, 'deployment_approved_at' => null]);
            }

            $before = $locked->status;
            $locked->forceFill(['status' => $next])->save();
            $this->audit->record('release.'.$next->value, ['subject' => $locked, 'actor' => $actor, 'before' => ['status' => $before->value], 'after' => ['reference' => $locked->reference, 'status' => $next->value], 'approval_status' => $next === ReleaseStatus::Approved ? 'approved' : null]);

            return $locked->refresh();
        });
    }

    /**
     * Sign the testing off. Not the release manager, and not anyone who ran one of its tests.
     *
     * @throws GovernanceRefused
     */
    public function signOff(Release $release, User $actor): Release
    {
        return DB::transaction(function () use ($release, $actor): Release {
            $locked = $this->lock($release);

            if ($locked->status !== ReleaseStatus::Ready) {
                throw new GovernanceRefused('Only a release whose tests have all passed can be signed off.');
            }

            if ($locked->uat_signed_off_by !== null) {
                throw new GovernanceRefused('The testing has already been signed off.');
            }

            $this->assertGate($locked);
            $this->different($locked->manager_id, $actor->getKey(), 'release');

            $tested = UatExecution::query()->whereIn('uat_case_id', $locked->cases()->select('id'))->where('executed_by', $actor->getKey())->exists();

            if ($tested) {
                throw new GovernanceRefused('You ran some of these tests, so someone else has to sign them off.');
            }

            $locked->forceFill(['uat_signed_off_by' => $actor->getKey(), 'uat_signed_off_at' => CarbonImmutable::now()])->save();
            $this->audit->record('release.signed_off', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference], 'approval_status' => 'approved']);

            return $locked->refresh();
        });
    }

    /** @return array{met: bool, unmet: list<string>, passed: int, cases: int, percent: int|null, threshold: int} */
    public function gate(Release $release): array
    {
        return $this->gate->check($release);
    }

    /** @throws GovernanceRefused */
    private function assertGate(Release $release): void
    {
        $check = $this->gate->check($release);

        if (! $check['met']) {
            throw new GovernanceRefused('The release is not ready: '.implode(' ', $check['unmet']));
        }
    }

    /** @throws GovernanceRefused */
    private function different(int $one, int $two, string $what): void
    {
        try {
            $this->guard->assertDifferentPeople($one, $two, $what);
        } catch (ApprovalRefused $e) {
            throw new GovernanceRefused($e->getMessage());
        }
    }

    /** Anything that changes what the gate would say, after the release left testing, takes it back (clearing the sign-off and the approval). */
    private function backToTesting(Release $release, User $actor, string $why): void
    {
        if (! in_array($release->status, [ReleaseStatus::Ready, ReleaseStatus::Approved], true)) {
            return;
        }

        $release->forceFill(['status' => ReleaseStatus::InUat, 'uat_signed_off_by' => null, 'uat_signed_off_at' => null, 'deployment_approved_by' => null, 'deployment_approved_at' => null])->save();
        $this->audit->record('release.reopened', ['subject' => $release, 'actor' => $actor, 'reason' => ucfirst($why).', so the release is back in user testing.', 'after' => ['reference' => $release->reference]]);
    }

    /** @throws GovernanceRefused */
    private function assertOpen(Release $release): void
    {
        if (! $release->status->isOpen()) {
            throw new GovernanceRefused('This release is finished and cannot change.');
        }
    }

    private function lock(Release $release): Release
    {
        return Release::query()->lockForUpdate()->findOrFail($release->getKey());
    }

    private function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
