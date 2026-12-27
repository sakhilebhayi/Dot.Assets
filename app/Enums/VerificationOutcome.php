<?php

declare(strict_types=1);

namespace App\Enums;

/** What the verifier found for one scanned code. */
enum VerificationOutcome: string
{
    case Present = 'present';
    case NotFound = 'not_found';
    case Unregistered = 'unregistered';

    public function label(): string
    {
        return match ($this) {
            self::Present => 'Present',
            self::NotFound => 'Not found',
            self::Unregistered => 'Found, not in the register',
        };
    }
}
