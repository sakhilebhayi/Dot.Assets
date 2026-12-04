<?php

declare(strict_types=1);

namespace App\Enums;

/** The operational status, separate from the lifecycle: where the lifecycle says what stage an asset is at, this says whether it is in use, idle or lost. */
enum AssetStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Missing = 'missing';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
