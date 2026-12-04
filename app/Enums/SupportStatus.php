<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * The life of a support call (spec sections 19 and 22). `transitions()` is the one table of what may follow what; SupportCalls refuses anything else and
 * tests/Feature/Support/golden/transitions.json pins it. Escalated is entered only by escalating (it keeps the call's reference and moves it to the next line's queue).
 */
enum SupportStatus: string
{
    case New = 'new';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case PendingRequester = 'pending_requester';
    case PendingVendor = 'pending_vendor';
    case Escalated = 'escalated';
    case Resolved = 'resolved';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Assigned => 'Assigned',
            self::InProgress => 'In progress',
            self::PendingRequester => 'Waiting for the requester',
            self::PendingVendor => 'Waiting for a supplier',
            self::Escalated => 'Escalated',
            self::Resolved => 'Resolved, awaiting confirmation',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** @return list<self> */
    public function transitions(): array
    {
        return match ($this) {
            self::New => [self::Assigned, self::InProgress, self::Escalated, self::Resolved, self::Cancelled],
            self::Assigned => [self::New, self::InProgress, self::PendingRequester, self::PendingVendor, self::Escalated, self::Resolved, self::Cancelled],
            self::InProgress => [self::Assigned, self::PendingRequester, self::PendingVendor, self::Escalated, self::Resolved, self::Cancelled],
            self::PendingRequester, self::PendingVendor => [self::InProgress, self::Escalated, self::Resolved, self::Cancelled],
            self::Escalated => [self::Assigned, self::InProgress, self::PendingRequester, self::PendingVendor, self::Escalated, self::Resolved, self::Cancelled],
            self::Resolved => [self::Closed, self::InProgress, self::New],
            self::Closed => [self::InProgress, self::New],
            self::Cancelled => [],
        };
    }

    public function canBecome(self $next): bool
    {
        return in_array($next, $this->transitions(), true);
    }

    /** Still being worked: the clocks run (unless paused) and the call is in a queue. */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Resolved, self::Closed, self::Cancelled], true);
    }

    public function isPending(): bool
    {
        return $this === self::PendingRequester || $this === self::PendingVendor;
    }
}
