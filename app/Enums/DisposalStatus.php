<?php

declare(strict_types=1);

namespace App\Enums;

/** requested -> asset_approved -> approved -> completed (the finance step is skipped when the organisation does not need it), or rejected / cancelled. */
enum DisposalStatus: string
{
    case Requested = 'requested';
    case AssetApproved = 'asset_approved';
    case Approved = 'approved';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::AssetApproved => 'Waiting for finance',
            self::Requested => 'Waiting for approval',
            default => ucfirst($this->value),
        };
    }

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Requested => [self::AssetApproved, self::Approved, self::Rejected, self::Cancelled],
            self::AssetApproved => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::Completed, self::Cancelled],
            self::Completed, self::Rejected, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::Requested, self::AssetApproved, self::Approved], true);
    }
}
