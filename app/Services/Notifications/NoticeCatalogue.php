<?php

declare(strict_types=1);

namespace App\Services\Notifications;

/**
 * Every kind of notice the platform raises, and which category it belongs to (spec section 32). The category decides the defaults a person starts with:
 *
 *  - transactional: something that needs the person or happened to their own work (a call assigned to them, a request waiting for their decision). In the app and by
 *    e-mail unless the person turned their e-mail off.
 *  - alerts: a heads-up they may or may not want (a warning before a deadline, something overdue, maintenance coming up, storage nearly full). In the app; e-mail only
 *    when the person opted in, and then it may wait for the daily digest or for the end of their quiet hours.
 *
 * A type that is not listed is transactional, so a new notice is never silently demoted to an alert.
 */
final class NoticeCatalogue
{
    public const TRANSACTIONAL = 'transactional';

    public const ALERTS = 'alerts';

    /** The only kinds of notice that may go out by SMS: urgent, and short enough to be understood from the title alone. */
    public const SMS_TYPES = ['support.sla_breach', 'support.escalated', 'incident.declared'];

    /** @var array<string, array{0: string, 1: string}> type => [category, what it says] */
    public const TYPES = [
        'support.new' => [self::TRANSACTIONAL, 'A new support call arrives'],
        'support.assigned' => [self::TRANSACTIONAL, 'A call is assigned to you'],
        'support.reply' => [self::TRANSACTIONAL, 'Someone replied on your call'],
        'support.escalated' => [self::TRANSACTIONAL, 'A call is escalated to your line'],
        'support.waiting' => [self::TRANSACTIONAL, 'A call is waiting on you'],
        'support.resolved' => [self::TRANSACTIONAL, 'Your call is resolved'],
        'support.confirmed' => [self::TRANSACTIONAL, 'The requester confirmed a resolution'],
        'support.reopened' => [self::TRANSACTIONAL, 'A call is reopened'],
        'support.sla_warning' => [self::ALERTS, 'A call is close to missing its target'],
        'support.sla_breach' => [self::TRANSACTIONAL, 'A call has missed its target'],
        'incident.declared' => [self::TRANSACTIONAL, 'A major incident is declared'],
        'problem.owner' => [self::TRANSACTIONAL, 'You own a problem'],
        'change.submitted' => [self::TRANSACTIONAL, 'A change request needs your decision'],
        'change.approved' => [self::TRANSACTIONAL, 'Your change request is approved'],
        'change.rejected' => [self::TRANSACTIONAL, 'Your change request is rejected'],
        'approval.requested' => [self::TRANSACTIONAL, 'A request needs your approval'],
        'approval.decided' => [self::TRANSACTIONAL, 'Your request was approved or rejected'],
        'movement.requested' => [self::TRANSACTIONAL, 'A movement needs your approval'],
        'movement.decided' => [self::TRANSACTIONAL, 'Your movement request was decided'],
        'movement.overdue' => [self::ALERTS, 'A movement is overdue'],
        'disposal.requested' => [self::TRANSACTIONAL, 'A disposal needs your decision'],
        'disposal.decided' => [self::TRANSACTIONAL, 'Your disposal request was decided'],
        'verification.assigned' => [self::TRANSACTIONAL, 'You were added to a verification project'],
        'verification.review' => [self::TRANSACTIONAL, 'A verification project is ready for review'],
        'maintenance.assigned' => [self::TRANSACTIONAL, 'A work order is assigned to you'],
        'maintenance.due' => [self::ALERTS, 'Maintenance is due or overdue'],
        'automation.report' => [self::ALERTS, 'An automation rule has something to report'],
        'integration.import_ready' => [self::TRANSACTIONAL, 'A scheduled import file is fetched and ready to review'],
        'storage.warning' => [self::ALERTS, 'Storage is nearly full'],
    ];

    public static function category(string $type): string
    {
        return self::TYPES[$type][0] ?? self::TRANSACTIONAL;
    }

    public static function describe(string $type): string
    {
        return self::TYPES[$type][1] ?? $type;
    }

    /** @return list<string> */
    public static function categories(): array
    {
        return [self::TRANSACTIONAL, self::ALERTS];
    }

    public static function categoryLabel(string $category): string
    {
        return $category === self::ALERTS ? 'Heads-ups (warnings, overdue, due soon)' : 'Things that need you or happened to your work';
    }
}
