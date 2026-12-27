<?php

declare(strict_types=1);

namespace App\Enums;

enum AssetOwnership: string
{
    case Owned = 'owned';
    case Leased = 'leased';
    case Donated = 'donated';
    case Loaned = 'loaned';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
