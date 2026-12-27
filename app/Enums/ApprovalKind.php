<?php

declare(strict_types=1);

namespace App\Enums;

/** What a request asks for (spec section 6: creation, transfer, disposal, write-off, reassignment, financial value changes). */
enum ApprovalKind: string
{
    case Creation = 'creation';
    case Transition = 'transition';
    case WriteOff = 'write_off';
    case Transfer = 'transfer';
    case Reassignment = 'reassignment';
    case ValueChange = 'value_change';

    public function label(): string
    {
        return match ($this) {
            self::Creation => 'Asset creation',
            self::Transition => 'Lifecycle change',
            self::WriteOff => 'Write-off',
            self::Transfer => 'Transfer',
            self::Reassignment => 'Reassignment',
            self::ValueChange => 'Financial value change',
        };
    }
}
