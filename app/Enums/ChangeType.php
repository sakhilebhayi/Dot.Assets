<?php

declare(strict_types=1);

namespace App\Enums;

/** The kind of change: a standard one is pre-approved, a normal one goes to the approvers, an emergency one is approved fast and reviewed after. */
enum ChangeType: string
{
    case Standard = 'standard';
    case Normal = 'normal';
    case Emergency = 'emergency';

    public function label(): string
    {
        return match ($this) {
            self::Standard => 'Standard',
            self::Normal => 'Normal',
            self::Emergency => 'Emergency',
        };
    }

    /** The permission-free default: how many different people must approve a change of this type. */
    public function defaultApprovals(): int
    {
        return match ($this) {
            self::Standard => 0,
            self::Normal => 2,
            self::Emergency => 1,
        };
    }
}
