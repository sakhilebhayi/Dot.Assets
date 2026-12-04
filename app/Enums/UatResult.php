<?php

declare(strict_types=1);

namespace App\Enums;

/** The result of one run of a UAT case. */
enum UatResult: string
{
    case Pass = 'pass';
    case Fail = 'fail';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Pass => 'Passed',
            self::Fail => 'Failed',
            self::Blocked => 'Blocked',
        };
    }
}
