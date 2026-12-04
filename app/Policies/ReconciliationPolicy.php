<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Services\Access\AccessResolver;

/**
 * Reconciliation works on the whole register and the whole financial register, so every permission here has to be held for the whole organisation (a person
 * confined to one department cannot reconcile). Whether the person deciding took part is the ApprovalGuard's rule where the decision is made.
 */
class ReconciliationPolicy
{
    public function __construct(private readonly AccessResolver $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ReconciliationView);
    }

    public function view(User $user, ReconciliationRun|ReconciliationException $record): bool
    {
        return $this->viewAny($user);
    }

    public function start(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ReconciliationRun);
    }

    public function work(User $user, ReconciliationRun|ReconciliationException|null $record = null): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ReconciliationWork);
    }

    public function decide(User $user, ReconciliationRun|ReconciliationException|null $record = null): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ReconciliationDecide);
    }

    public function signoff(User $user, ReconciliationRun $run): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ReconciliationSignoff);
    }

    public function configure(User $user): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ReconciliationConfigure);
    }

    public function export(User $user, ReconciliationRun $run): bool
    {
        return $this->access->canAcrossOrganisation($user, Permission::ReconciliationExport);
    }
}
