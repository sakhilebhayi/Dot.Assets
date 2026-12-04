<?php

declare(strict_types=1);

namespace App\Services\Verification;

use App\Enums\DiscrepancyStatus;
use App\Enums\DiscrepancyType;
use App\Enums\Permission;
use App\Enums\VerificationStatus;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Services\Access\ApprovalGuard;
use App\Services\Access\ApprovalRefused;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The life of a verification project: draft, active (verifiers scan), closed (never-scanned assets become discrepancies, no more scans), reviewed
 * (someone who took no part approves the results once every discrepancy is decided). Each step is one transaction with an audit entry.
 */
class VerificationProjects
{
    public function __construct(
        private readonly AuditLog $audit,
        private readonly ApprovalGuard $guard,
        private readonly ProjectScope $scope,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, array $data): VerificationProject
    {
        return DB::transaction(function () use ($actor, $data): VerificationProject {
            $project = VerificationProject::query()->create($this->fields($data) + ['status' => VerificationStatus::Draft, 'created_by' => $actor->getKey()]);

            $this->audit->record('verification.project.created', ['subject' => $project, 'actor' => $actor, 'after' => $this->snapshot($project)]);

            return $project;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(User $actor, VerificationProject $project, array $data): VerificationProject
    {
        return DB::transaction(function () use ($actor, $project, $data): VerificationProject {
            $project = $this->locked($project);

            if ($project->status !== VerificationStatus::Draft) {
                throw new VerificationRefused('Only a draft project can be changed. Once it is running, its scope and period are fixed.');
            }

            $before = $this->snapshot($project);
            $project->fill($this->fields($data))->save();

            $this->audit->record('verification.project.updated', ['subject' => $project, 'actor' => $actor, 'before' => $before, 'after' => $this->snapshot($project)]);

            return $project;
        });
    }

    /**
     * Set who verifies. Only people whose role lets them verify may be named; a running project may add and remove people, a closed one may not.
     *
     * @param  list<int>  $userIds
     */
    public function setVerifiers(User $actor, VerificationProject $project, array $userIds): VerificationProject
    {
        return DB::transaction(function () use ($actor, $project, $userIds): VerificationProject {
            $project = $this->locked($project);

            if ($project->status === VerificationStatus::Closed) {
                throw new VerificationRefused('A closed project cannot change its verifiers.');
            }

            $userIds = array_values(array_unique(array_map('intval', $userIds)));
            $eligible = array_map(fn (User $u) => $u->getKey(), $this->eligibleVerifiers()->all());
            $unknown = array_diff($userIds, $eligible);

            if ($unknown !== []) {
                throw new VerificationRefused('Someone chosen cannot verify here: they need a role that allows scanning (for example Verification Officer).');
            }

            $current = $project->verifiers()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
            $project->verifiers()->sync(array_fill_keys($userIds, ['organisation_id' => $project->organisation_id]));

            if ($project->status === VerificationStatus::Active && $userIds === []) {
                throw new VerificationRefused('A running project needs at least one verifier.');
            }

            $added = array_values(array_diff($userIds, $current));
            $removed = array_values(array_diff($current, $userIds));

            if ($added !== [] || $removed !== []) {
                $this->audit->record('verification.project.verifiers_changed', ['subject' => $project, 'actor' => $actor, 'before' => ['verifiers' => $current], 'after' => ['verifiers' => $userIds]]);
            }

            return $project;
        });
    }

    public function activate(User $actor, VerificationProject $project): VerificationProject
    {
        return $this->move($actor, $project, VerificationStatus::Active, function (VerificationProject $p) use ($actor): void {
            if ($p->verifiers()->count() === 0) {
                throw new VerificationRefused('Name at least one verifier before starting the project.');
            }

            if ($this->scope->assets($p)->doesntExist()) {
                throw new VerificationRefused('Nothing in the register falls in this scope, so there is nothing to verify. Change the scope first.');
            }

            $p->forceFill(['activated_by' => $actor->getKey(), 'activated_at' => now(), 'expected_count' => $this->scope->assets($p)->count()]);
        }, 'verification.project.activated');
    }

    /** Close the project: no more scans, and every asset in scope that was never scanned becomes a "never scanned" discrepancy. */
    public function close(User $actor, VerificationProject $project): VerificationProject
    {
        return $this->move($actor, $project, VerificationStatus::Closed, function (VerificationProject $p) use ($actor): void {
            $p->forceFill(['closed_by' => $actor->getKey(), 'closed_at' => now(), 'expected_count' => $this->scope->assets($p)->count()]);

            $seen = DB::table('verification_records')->where('project_id', $p->getKey())->where('is_current', true)->whereNotNull('asset_id')->select('asset_id');
            $flagged = DB::table('verification_discrepancies')->where('project_id', $p->getKey())->where('type', DiscrepancyType::NotScanned->value)->select('asset_id');

            $this->scope->assets($p)->whereNotIn('assets.id', $seen)->whereNotIn('assets.id', $flagged)->select('assets.id')->orderBy('assets.id')->chunkById(500, function ($assets) use ($p): void {
                $now = now()->format('Y-m-d H:i:s');
                DB::table('verification_discrepancies')->insert($assets->map(fn ($a) => [
                    'organisation_id' => $p->organisation_id, 'project_id' => $p->getKey(), 'record_id' => null, 'asset_id' => $a->id,
                    'type' => DiscrepancyType::NotScanned->value, 'detail' => json_encode(['note' => 'In scope, never scanned before the project closed.']),
                    'status' => DiscrepancyStatus::Open->value, 'register_changed' => false, 'created_at' => $now, 'updated_at' => $now,
                ])->all());
            }, 'assets.id', 'id');
        }, 'verification.project.closed');
    }

    /**
     * Approve the results of a closed project. Nobody who verified, was assigned, started or closed it may do so, and every discrepancy must be decided.
     *
     * @throws ApprovalRefused
     */
    public function review(User $reviewer, VerificationProject $project, ?string $note = null): VerificationProject
    {
        return DB::transaction(function () use ($reviewer, $project, $note): VerificationProject {
            $project = $this->locked($project);

            if ($project->status !== VerificationStatus::Closed) {
                throw new VerificationRefused('Results can be approved once the project is closed.');
            }

            if ($project->isReviewed()) {
                throw new VerificationRefused('The results of this project are already approved.');
            }

            $took = array_filter(array_merge(
                [$project->closed_by, $project->activated_by],
                $project->verifiers()->pluck('users.id')->all(),
                DB::table('verification_records')->where('project_id', $project->getKey())->distinct()->pluck('verified_by')->all(),
            ));

            foreach (array_unique($took) as $id) {
                $this->guard->assertDifferentPeople((int) $id, (int) $reviewer->getKey(), 'verification results');
            }

            $open = VerificationDiscrepancy::query()->where('project_id', $project->getKey())->where('status', DiscrepancyStatus::Open->value)->count();

            if ($open > 0) {
                throw new VerificationRefused("{$open} discrepanc".($open === 1 ? 'y is' : 'ies are').' still open. Decide each one first.');
            }

            $project->forceFill(['reviewed_by' => $reviewer->getKey(), 'reviewed_at' => now(), 'review_note' => $note !== null ? mb_substr($note, 0, 500) : null])->save();

            $this->audit->record('verification.project.reviewed', ['subject' => $project, 'actor' => $reviewer, 'reason' => $note, 'approval_status' => 'approved', 'after' => ['reviewed_by' => $reviewer->getKey()]]);

            return $project;
        });
    }

    /**
     * People who hold, in this organisation, a role that lets them scan.
     *
     * @return Collection<int, User>
     */
    public function eligibleVerifiers(): Collection
    {
        $ids = RoleAssignment::query()->get()
            ->filter(fn (RoleAssignment $a) => $a->role->grants(Permission::VerificationPerform))
            ->pluck('user_id')->unique()->values()->all();

        return User::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'email']);
    }

    /** @param  callable(VerificationProject): void  $prepare */
    private function move(User $actor, VerificationProject $project, VerificationStatus $to, callable $prepare, string $action): VerificationProject
    {
        return DB::transaction(function () use ($actor, $project, $to, $prepare, $action): VerificationProject {
            $project = $this->locked($project);

            if (! $project->status->canMoveTo($to)) {
                throw new VerificationRefused("A {$project->status->value} project cannot become {$to->value}.");
            }

            $from = $project->status;
            $prepare($project);
            $project->forceFill(['status' => $to])->save();

            $this->audit->record($action, ['subject' => $project, 'actor' => $actor, 'before' => ['status' => $from->value], 'after' => ['status' => $to->value]]);

            return $project;
        });
    }

    private function locked(VerificationProject $project): VerificationProject
    {
        return VerificationProject::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(array $data): array
    {
        return [
            'name' => mb_substr(trim((string) $data['name']), 0, 160),
            'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
            'period_start' => $data['period_start'],
            'period_end' => $data['period_end'],
            'department_id' => $data['department_id'] ?? null,
            'cost_centre_id' => $data['cost_centre_id'] ?? null,
            'location_id' => $data['location_id'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(VerificationProject $project): array
    {
        return [
            'name' => $project->name, 'status' => $project->status->value, 'period_start' => $project->period_start->toDateString(), 'period_end' => $project->period_end->toDateString(),
            'department_id' => $project->department_id, 'cost_centre_id' => $project->cost_centre_id, 'location_id' => $project->location_id,
        ];
    }
}
