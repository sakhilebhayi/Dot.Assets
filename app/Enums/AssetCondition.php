<?php

namespace App\Enums;

enum AssetCondition: string
{
    case New = 'new';
    case Good = 'good';
    case Fair = 'fair';
    case Poor = 'poor';
    case Damaged = 'damaged';
    case BeyondRepair = 'beyond_repair';
    case Obsolete = 'obsolete';

    public function label(): string
    {
        return match ($this) {
            self::BeyondRepair => 'Beyond economical repair',
            default => ucfirst($this->value),
        };
    }
}
