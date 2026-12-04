<?php

declare(strict_types=1);

namespace App\Enums;

/** Open until a supervisor decides. Accepted: the register was changed to match what was found. Resolved: explained or dismissed, register unchanged. */
enum DiscrepancyStatus: string
{
    case Open = 'open';
    case Accepted = 'accepted';
    case Resolved = 'resolved';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
