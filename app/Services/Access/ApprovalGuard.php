<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\Permission;
use App\Models\ApprovalRequest;
use App\Models\User;

/**
 * Segregation of duties (spec sections 4 and 6): the person who proposes a change can never be the person who approves it, and an approver must hold the
 * approve permission for the asset in question. Every approval in the platform goes through here (assets today; exceptions, change requests and
 * timesheets reuse assertDifferentPeople() when they arrive).
 */
class ApprovalGuard
{
    public function __construct(private readonly AccessResolver $access) {}

    /** @throws ApprovalRefused */
    public function assertDifferentPeople(int $proposerId, int $deciderId, string $what = 'request'): void
    {
        if ($proposerId === $deciderId) {
            throw new ApprovalRefused("You cannot approve or reject your own {$what}. Someone else has to decide it.");
        }
    }

    /** @throws ApprovalRefused */
    public function ensureCanDecide(User $decider, ApprovalRequest $request): void
    {
        if (! $request->isPending()) {
            throw new ApprovalRefused('This request has already been decided.');
        }

        $this->assertDifferentPeople($request->proposed_by, $decider->getKey());

        $asset = $request->asset;

        if ($asset === null || ! $this->access->canOn($decider, Permission::AssetsApprove, $asset)) {
            throw new ApprovalRefused('You do not have the right to decide requests for this asset.');
        }
    }

    public function canDecide(User $decider, ApprovalRequest $request): bool
    {
        try {
            $this->ensureCanDecide($decider, $request);

            return true;
        } catch (ApprovalRefused) {
            return false;
        }
    }
}
