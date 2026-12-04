<?php

declare(strict_types=1);

namespace App\Enums;

/** How an exception is closed (spec section 12). Every one is proposed by one person and decided by another. */
enum ResolutionKind: string
{
    case UpdateRegister = 'update_register';
    case FlagFinance = 'flag_finance';
    case AcceptVariance = 'accept_variance';
    case WriteOff = 'write_off';
    case NewAsset = 'new_asset';
    case LinkMatch = 'link_match';

    public function label(): string
    {
        return match ($this) {
            self::UpdateRegister => 'Update the register to agree with finance',
            self::FlagFinance => 'Finance record to be corrected (flag it)',
            self::AcceptVariance => 'Accept the variance, with a reason',
            self::WriteOff => 'Write the asset off',
            self::NewAsset => 'Register it as a new asset',
            self::LinkMatch => 'These are the same asset (link them)',
        };
    }

    /** Does carrying this out change the asset register? */
    public function changesRegister(): bool
    {
        return in_array($this, [self::UpdateRegister, self::WriteOff, self::NewAsset], true);
    }
}
