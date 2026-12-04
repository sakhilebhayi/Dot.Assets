<?php

declare(strict_types=1);

namespace App\Enums;

/** Where a quarterly SLA review stands. */
enum ReviewStatus: string
{
    case Draft = 'draft';
    case SignedOff = 'signed_off';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::SignedOff => 'Signed off',
        };
    }
}
