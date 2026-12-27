<?php

declare(strict_types=1);

namespace App\Enums;

/** The life of a release (spec section 25). Pinned by tests/Feature/Governance/golden/release-transitions.json. */
enum ReleaseStatus: string
{
    case Planned = 'planned';
    case InUat = 'in_uat';
    case Ready = 'ready';
    case Approved = 'approved';
    case Deployed = 'deployed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Planned => 'Planned',
            self::InUat => 'In user testing',
            self::Ready => 'Tested, waiting for deployment approval',
            self::Approved => 'Approved for deployment',
            self::Deployed => 'Deployed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** @return list<self> */
    public function transitions(): array
    {
        return match ($this) {
            self::Planned => [self::InUat, self::Cancelled],
            self::InUat => [self::Ready, self::Planned, self::Cancelled],
            self::Ready => [self::Approved, self::InUat, self::Cancelled],
            self::Approved => [self::Deployed, self::InUat, self::Cancelled],
            self::Deployed, self::Cancelled => [],
        };
    }

    public function isOpen(): bool
    {
        return ! in_array($this, [self::Deployed, self::Cancelled], true);
    }
}
