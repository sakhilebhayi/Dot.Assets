<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\SupportStatus;
use App\Models\SupportCall;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Support\SupportLines;

/**
 * Who may do what with a call. Anyone with a role can open the support area and sees the calls they logged; people who work support (or audit it) see every call
 * and the internal notes. The requester can reply, attach, cancel (until it is resolved), confirm a fix and reopen; the three support roles work the calls their line covers.
 */
class SupportCallPolicy
{
    public function __construct(private readonly AccessResolver $access, private readonly SupportLines $lines) {}

    public function viewAny(User $user): bool
    {
        return $this->access->can($user, Permission::SupportAccess);
    }

    public function view(User $user, SupportCall $call): bool
    {
        return $this->isRequester($user, $call) ? $this->access->can($user, Permission::SupportAccess) : $this->inScope($user, $call, Permission::SupportView);
    }

    public function create(User $user): bool
    {
        return $this->access->can($user, Permission::SupportCreate);
    }

    /** Internal notes and the service-level detail are for staff and auditors, never the requester as such. */
    public function viewInternal(User $user): bool
    {
        return $this->access->can($user, Permission::SupportView);
    }

    /** Take it, start, wait, resolve: a support person whose line covers the call. */
    public function work(User $user, SupportCall $call): bool
    {
        return $this->inScope($user, $call, Permission::SupportWork) && $this->lines->canWork($user, $call->line);
    }

    public function assign(User $user, SupportCall $call): bool
    {
        return $this->inScope($user, $call, Permission::SupportAssign);
    }

    public function escalate(User $user, SupportCall $call): bool
    {
        return $this->inScope($user, $call, Permission::SupportEscalate) && $this->lines->canWork($user, $call->line) && $call->line < SupportLines::MAX;
    }

    public function reply(User $user, SupportCall $call): bool
    {
        return $this->isRequester($user, $call) || $this->inScope($user, $call, Permission::SupportWork);
    }

    public function note(User $user, SupportCall $call): bool
    {
        return $this->inScope($user, $call, Permission::SupportWork);
    }

    /** The requester says it is fixed, or not. */
    public function confirm(User $user, SupportCall $call): bool
    {
        return $this->isRequester($user, $call) && $call->status === SupportStatus::Resolved;
    }

    public function reopen(User $user, SupportCall $call): bool
    {
        return in_array($call->status, [SupportStatus::Resolved, SupportStatus::Closed], true) && ($this->isRequester($user, $call) || $this->inScope($user, $call, Permission::SupportWork));
    }

    public function cancel(User $user, SupportCall $call): bool
    {
        if (! $call->status->isOpen()) {
            return false;
        }

        return $this->isRequester($user, $call) || $this->inScope($user, $call, Permission::SupportWork);
    }

    public function export(User $user): bool
    {
        return $this->access->can($user, Permission::SupportExport);
    }

    public function configure(User $user): bool
    {
        return $this->access->can($user, Permission::SupportConfigure);
    }

    /** The person holds the permission and the call is inside what their role covers: whole-company roles for any call, a narrowed role only for a call about assets it covers. */
    private function inScope(User $user, SupportCall $call, Permission $permission): bool
    {
        return $this->access->can($user, $permission) && $this->access->coversLinkedAssets($user, $permission, $call->assets());
    }

    private function isRequester(User $user, SupportCall $call): bool
    {
        return $call->requester_id === $user->getKey();
    }
}
