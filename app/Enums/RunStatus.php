<?php

declare(strict_types=1);

namespace App\Enums;

enum RunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Approved = 'approved';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Waiting to start',
            self::Running => 'Running',
            self::Completed => 'Ready to review',
            self::Failed => 'Failed',
            self::Approved => 'Signed off',
        };
    }
}
