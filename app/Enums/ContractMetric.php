<?php

declare(strict_types=1);

namespace App\Enums;

/** What a contract promises: calls answered, calls fixed, or the service being up. */
enum ContractMetric: string
{
    case Response = 'response';
    case Resolution = 'resolution';
    case Availability = 'availability';

    public function label(): string
    {
        return match ($this) {
            self::Response => 'Response within target',
            self::Resolution => 'Resolution within target',
            self::Availability => 'Availability',
        };
    }
}
