<?php

declare(strict_types=1);

namespace App\Enums;

/** requested -> approved -> in_transit -> completed, or rejected / cancelled on the way. Golden-tested (next()). */
enum MovementStatus: string
{
    case Requested = 'requested';
    case Approved = 'approved';
    case InTransit = 'in_transit';
    case Completed = 'completed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::InTransit => 'In transit',
            default => ucfirst($this->value),
        };
    }

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Requested => [self::Approved, self::Rejected, self::Cancelled],
            self::Approved => [self::InTransit, self::Cancelled],
            self::InTransit => [self::Completed, self::Cancelled],
            self::Completed, self::Rejected, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    /** Still holds its assets (they cannot be in another movement or a disposal). */
    public function isOpen(): bool
    {
        return in_array($this, [self::Requested, self::Approved, self::InTransit], true);
    }
}
