<?php

declare(strict_types=1);

namespace App\Enums;

enum SupportCategory: string
{
    case Hardware = 'hardware';
    case Software = 'software';
    case Network = 'network';
    case Access = 'access';
    case Register = 'register';
    case Facilities = 'facilities';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Hardware => 'Hardware',
            self::Software => 'Software',
            self::Network => 'Network',
            self::Access => 'Access and accounts',
            self::Register => 'Asset register',
            self::Facilities => 'Facilities and maintenance',
            self::Other => 'Other',
        };
    }
}
