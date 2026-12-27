<?php

declare(strict_types=1);

namespace App\Enums;

/** One line of a call's history. Comments are the only ones a person writes; everything else records what happened. */
enum SupportEventKind: string
{
    case Created = 'created';
    case Assigned = 'assigned';
    case Status = 'status';
    case Escalated = 'escalated';
    case Comment = 'comment';
    case Note = 'note';
    case SlaWarning = 'sla_warning';
    case SlaBreach = 'sla_breach';
    case Linked = 'linked';
    case Attachment = 'attachment';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'Logged',
            self::Assigned => 'Assigned',
            self::Status => 'Status changed',
            self::Escalated => 'Escalated',
            self::Comment => 'Reply',
            self::Note => 'Internal note',
            self::SlaWarning => 'Approaching its target',
            self::SlaBreach => 'Target missed',
            self::Linked => 'Linked',
            self::Attachment => 'Attachment',
        };
    }
}
