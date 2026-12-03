<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * An in-app notice about a support call, problem or incident (P6). It goes to the person's notifications only: e-mail, preferences and unsubscribe arrive with the
 * notification engine in P9. The row holds what the page shows (a title, one sentence and where to go), never the text of a comment.
 */
class SupportNotice extends Notification
{
    use Queueable;

    public function __construct(public readonly string $type, public readonly string $title, public readonly string $message, public readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, string> */
    public function toArray(object $notifiable): array
    {
        return ['type' => $this->type, 'title' => $this->title, 'message' => $this->message, 'url' => $this->url];
    }
}
