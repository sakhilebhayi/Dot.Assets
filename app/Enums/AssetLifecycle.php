<?php

namespace App\Enums;

/** Spec section 6. The allowed moves are data (next()), pinned by a golden test; RETIRED and DISPOSED need an approval by a second person. */
enum AssetLifecycle: string
{
    case Planned = 'planned';
    case Procured = 'procured';
    case Received = 'received';
    case Registered = 'registered';
    case Tagged = 'tagged';
    case Assigned = 'assigned';
    case InService = 'in_service';
    case Transferred = 'transferred';
    case UnderMaintenance = 'under_maintenance';
    case Retired = 'retired';
    case Disposed = 'disposed';

    public function label(): string
    {
        return match ($this) {
            self::InService => 'In service',
            self::UnderMaintenance => 'Under maintenance',
            default => ucfirst($this->value),
        };
    }

    /** @return list<self> */
    public function next(): array
    {
        return match ($this) {
            self::Planned => [self::Procured],
            self::Procured => [self::Received],
            self::Received => [self::Registered],
            self::Registered => [self::Tagged],
            self::Tagged => [self::Assigned],
            self::Assigned => [self::InService],
            self::InService => [self::Transferred, self::UnderMaintenance, self::Retired],
            self::Transferred => [self::InService],
            self::UnderMaintenance => [self::InService, self::Retired],
            self::Retired => [self::Disposed, self::InService],
            self::Disposed => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    public function needsApproval(): bool
    {
        return in_array($this, [self::Retired, self::Disposed], true);
    }

    public function isFinal(): bool
    {
        return $this === self::Disposed;
    }
}
