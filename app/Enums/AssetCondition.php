<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Spec section 17. The values are fixed in code; what an organisation chooses is which of them it offers, what it calls them and how many steps a drop must be
 * before it is flagged (register_settings, ConditionScale). `rank()` runs from best (0) to worst, and is what a deterioration is measured in.
 */
enum AssetCondition: string
{
    case New = 'new';
    case Excellent = 'excellent';
    case Good = 'good';
    case Fair = 'fair';
    case Poor = 'poor';
    case Damaged = 'damaged';
    case BeyondRepair = 'beyond_repair';
    case Obsolete = 'obsolete';
    case Missing = 'missing';

    public function label(): string
    {
        return match ($this) {
            self::BeyondRepair => 'Beyond economical repair',
            default => ucfirst($this->value),
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::New => 0,
            self::Excellent => 1,
            self::Good => 2,
            self::Fair => 3,
            self::Poor => 4,
            self::Damaged => 5,
            self::BeyondRepair => 6,
            self::Obsolete => 7,
            self::Missing => 8,
        };
    }
}
