<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a verification result does not agree with the register. Each has a typed detail and a reviewer's decision. */
enum DiscrepancyType: string
{
    case NotFound = 'not_found';
    case NotScanned = 'not_scanned';
    case Unregistered = 'unregistered';
    case LocationMismatch = 'location_mismatch';
    case ConditionChange = 'condition_change';
    case CustodianMismatch = 'custodian_mismatch';
    case OutsideScope = 'outside_scope';
    case ChangedSinceDownload = 'changed_since_download';
    case InactiveAssetFound = 'inactive_asset_found';

    public function label(): string
    {
        return match ($this) {
            self::NotFound => 'Reported not found',
            self::NotScanned => 'Never scanned',
            self::Unregistered => 'Found, not in the register',
            self::LocationMismatch => 'Found in a different location',
            self::ConditionChange => 'Condition differs',
            self::CustodianMismatch => 'Different responsible person',
            self::OutsideScope => 'Outside the project scope',
            self::ChangedSinceDownload => 'Register changed since the list was downloaded',
            self::InactiveAssetFound => 'Retired or disposed asset found',
        };
    }

    /** Can accepting this change the register? (Only location, condition and responsible person; the rest are recorded and resolved.) */
    public function changesRegister(): bool
    {
        return in_array($this, [self::LocationMismatch, self::ConditionChange, self::CustodianMismatch], true);
    }
}
