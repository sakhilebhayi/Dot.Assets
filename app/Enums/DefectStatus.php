<?php

declare(strict_types=1);

namespace App\Enums;

/** Where a defect found in testing stands. */
enum DefectStatus: string
{
    case Open = 'open';
    case Fixed = 'fixed';
    case Verified = 'verified';
    case Accepted = 'accepted';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Fixed => 'Fixed, to be checked',
            self::Verified => 'Checked',
            self::Accepted => 'Accepted as it is',
            self::Closed => 'Closed',
        };
    }

    /** A defect that has not been checked or accepted still counts against a release. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Open, self::Fixed], true);
    }
}
