<?php

declare(strict_types=1);

namespace App\Enums;

/** open: nobody has proposed a way out. proposed: waiting for a second person. resolved: decided. superseded: a newer run of the same series replaced it. */
enum ExceptionStatus: string
{
    case Open = 'open';
    case Proposed = 'proposed';
    case Resolved = 'resolved';
    case Superseded = 'superseded';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Proposed => 'Waiting for a decision',
            self::Resolved => 'Resolved',
            self::Superseded => 'Replaced by a newer run',
        };
    }

    public function isActive(): bool
    {
        return $this === self::Open || $this === self::Proposed;
    }
}
