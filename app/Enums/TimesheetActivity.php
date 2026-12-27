<?php

declare(strict_types=1);

namespace App\Enums;

/** What the time was spent on. */
enum TimesheetActivity: string
{
    case Support = 'support';
    case Verification = 'verification';
    case Maintenance = 'maintenance';
    case Project = 'project';
    case Training = 'training';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Support => 'Support',
            self::Verification => 'Verification',
            self::Maintenance => 'Maintenance',
            self::Project => 'Project work',
            self::Training => 'Training',
            self::Other => 'Other',
        };
    }
}
