<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

/**
 * The events a webhook can subscribe to. Each is the name of an entry in the audit chain, so a webhook is a live feed of the audit trail and can never say anything
 * the audit trail does not. The payload carries only the event, when, and the kind and number of the thing it is about (no names, values or notes): the receiver asks
 * the API for the rest, with a token that has to be allowed to see it.
 */
final class WebhookEvents
{
    /** @var array<string, string> */
    public const ALL = [
        'asset.created' => 'An asset was registered',
        'asset.updated' => 'An asset changed',
        'approval.requested' => 'A change to an asset waits for approval',
        'approval.rejected' => 'A change to an asset was rejected',
        'import.applied' => 'An import was applied',
        'import.failed' => 'An import failed',
        'movement.requested' => 'A movement was requested',
        'movement.dispatched' => 'A movement was dispatched',
        'movement.completed' => 'A movement was completed',
        'disposal.requested' => 'A disposal was requested',
        'disposal.completed' => 'A disposal was completed',
        'verification.project.created' => 'A verification project was created',
        'verification.project.reviewed' => 'A verification project was reviewed',
        'reconciliation.run.completed' => 'A reconciliation run completed',
        'reconciliation.run.signed_off' => 'A reconciliation run was signed off',
        'reconciliation.exception.assigned' => 'A reconciliation case was assigned',
        'support.call.created' => 'A support call was logged',
        'support.call.escalated' => 'A support call was escalated',
        'support.call.resolved' => 'A support call was resolved',
        'incident.declared' => 'A major incident was declared',
        'change.approved' => 'A change request was approved',
        'change.rejected' => 'A change request was rejected',
        'maintenance.work_order_raised' => 'A work order was raised',
        'maintenance.work_order_completed' => 'A work order was completed',
        'report.delivered' => 'A scheduled report was delivered',
        'review.signed_off' => 'A quarterly SLA review was signed off',
        'contract.expired' => 'A service contract expired',
    ];

    public static function exists(string $event): bool
    {
        return isset(self::ALL[$event]);
    }
}
