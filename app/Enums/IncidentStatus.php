<?php

declare(strict_types=1);

namespace App\Enums;

enum IncidentStatus: string
{
    case Open = 'open';
    case Mitigated = 'mitigated';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** @return list<self> */
    public function transitions(): array
    {
        return match ($this) {
            self::Open => [self::Mitigated, self::Resolved],
            self::Mitigated => [self::Open, self::Resolved],
            self::Resolved => [self::Open, self::Closed],
            self::Closed => [],
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Open || $this === self::Mitigated;
    }
}
