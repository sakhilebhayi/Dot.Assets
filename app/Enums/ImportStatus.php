<?php

declare(strict_types=1);

namespace App\Enums;

enum ImportStatus: string
{
    case Uploaded = 'uploaded';
    case Mapped = 'mapped';
    case Validating = 'validating';
    case Validated = 'validated';
    case AwaitingApproval = 'awaiting_approval';
    case Approved = 'approved';
    case Applying = 'applying';
    case Applied = 'applied';
    case Rejected = 'rejected';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case RolledBack = 'rolled_back';

    public function label(): string
    {
        return match ($this) {
            self::Uploaded => 'Uploaded',
            self::Mapped => 'Columns mapped',
            self::Validating => 'Checking',
            self::Validated => 'Checked',
            self::AwaitingApproval => 'Waiting for approval',
            self::Approved => 'Approved',
            self::Applying => 'Importing',
            self::Applied => 'Imported',
            self::Rejected => 'Rejected',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
            self::RolledBack => 'Rolled back',
        };
    }

    /** The tone the status badge takes. */
    public function tone(): string
    {
        return match ($this) {
            self::Applied => 'pos',
            self::Failed, self::Rejected => 'crit',
            self::AwaitingApproval, self::Approved, self::Applying, self::Validating => 'warn',
            default => 'neutral',
        };
    }

    /** A batch in one of these states holds its file fingerprint (batch_key); the others released it. */
    public function holdsKey(): bool
    {
        return in_array($this, [self::Uploaded, self::Mapped, self::Validating, self::Validated, self::AwaitingApproval, self::Approved, self::Applying, self::Applied], true);
    }

    public function isBusy(): bool
    {
        return in_array($this, [self::Validating, self::Applying], true);
    }
}
