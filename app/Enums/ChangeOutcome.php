<?php

declare(strict_types=1);

namespace App\Enums;

/** How a change turned out, written in its post-implementation review. */
enum ChangeOutcome: string
{
    case Successful = 'successful';
    case SuccessfulIssues = 'successful_issues';
    case Failed = 'failed';
    case RolledBack = 'rolled_back';

    public function label(): string
    {
        return match ($this) {
            self::Successful => 'Successful',
            self::SuccessfulIssues => 'Successful with issues',
            self::Failed => 'Failed',
            self::RolledBack => 'Rolled back',
        };
    }
}
