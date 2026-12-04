<?php

declare(strict_types=1);

namespace App\Enums;

/** What a support call is (spec section 18). A change request is a P7 record; a problem is its own record (App\Models\Problem). */
enum SupportKind: string
{
    case Incident = 'incident';
    case ServiceRequest = 'service_request';
    case MaintenanceRequest = 'maintenance_request';

    public function label(): string
    {
        return match ($this) {
            self::Incident => 'Incident',
            self::ServiceRequest => 'Service request',
            self::MaintenanceRequest => 'Maintenance request',
        };
    }
}
