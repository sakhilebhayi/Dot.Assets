<?php

declare(strict_types=1);

namespace App\Enums;

/** pending (not yet seen at the other end), received (scanned there), applied (the register now says so), not_received (closed without it), skipped (the asset changed or went and the move could not be applied). */
enum MovementItemStatus: string
{
    case Pending = 'pending';
    case Received = 'received';
    case Applied = 'applied';
    case NotReceived = 'not_received';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::NotReceived => 'Not received',
            default => ucfirst($this->value),
        };
    }
}
