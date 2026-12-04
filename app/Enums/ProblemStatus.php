<?php

declare(strict_types=1);

namespace App\Enums;

enum ProblemStatus: string
{
    case Open = 'open';
    case Investigating = 'investigating';
    case KnownError = 'known_error';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Investigating => 'Investigating',
            self::KnownError => 'Known error',
            self::Resolved => 'Resolved',
            self::Closed => 'Closed',
        };
    }

    /** @return list<self> */
    public function transitions(): array
    {
        return match ($this) {
            self::Open => [self::Investigating, self::KnownError, self::Resolved],
            self::Investigating => [self::KnownError, self::Resolved, self::Open],
            self::KnownError => [self::Investigating, self::Resolved],
            self::Resolved => [self::Investigating, self::Closed],
            self::Closed => [],
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Resolved, self::Closed], true);
    }
}
