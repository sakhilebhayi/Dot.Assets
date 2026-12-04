<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The life of a change request (spec section 24). The table of what may follow what is pinned by tests/Feature/Governance/golden/change-transitions.json.
 * A standard change is approved the moment it is submitted; a rejected one can be reworked; a closed or cancelled one is finished.
 */
enum ChangeStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Scheduled = 'scheduled';
    case InProgress = 'in_progress';
    case Implemented = 'implemented';
    case Reviewed = 'reviewed';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Submitted => 'Waiting for approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Scheduled => 'Scheduled',
            self::InProgress => 'Being carried out',
            self::Implemented => 'Carried out',
            self::Reviewed => 'Reviewed',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** @return list<self> */
    public function transitions(): array
    {
        return match ($this) {
            self::Draft => [self::Submitted, self::Cancelled],
            self::Submitted => [self::Approved, self::Rejected, self::Draft, self::Cancelled],
            self::Approved => [self::Scheduled, self::Cancelled],
            self::Rejected => [self::Draft, self::Closed],
            self::Scheduled => [self::InProgress, self::Approved, self::Cancelled],
            self::InProgress => [self::Implemented],
            self::Implemented => [self::Reviewed],
            self::Reviewed => [self::Closed],
            self::Closed, self::Cancelled => [],
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Closed, self::Cancelled, self::Rejected], true);
    }

    /** A change in these states holds its window: another change on the same assets must not overlap it. */
    public function holdsWindow(): bool
    {
        return in_array($this, [self::Submitted, self::Approved, self::Scheduled, self::InProgress], true);
    }

    /** The statuses a release may carry (a change not yet approved cannot go live). */
    public function isApprovedOrBeyond(): bool
    {
        return in_array($this, [self::Approved, self::Scheduled, self::InProgress, self::Implemented, self::Reviewed, self::Closed], true);
    }
}
