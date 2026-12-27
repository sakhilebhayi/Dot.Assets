<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Models\SupportCall;
use App\Models\User;
use App\Notifications\SupportNotice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Who is told what (in-app, P6; e-mail with the notification engine in P9). A notice is a convenience: a failure to write one is logged by the framework and
 * never fails or rolls back the action that raised it, and nobody is told about their own action.
 */
class SupportNotices
{
    /** @param  iterable<User>  $people */
    public function call(iterable $people, string $type, string $title, SupportCall $call, string $message, ?int $exceptUserId = null): void
    {
        $this->send($people, new SupportNotice($type, $title, $message, route('support.show', $call)), $exceptUserId);
    }

    /** @param  iterable<User>  $people */
    public function to(iterable $people, string $type, string $title, string $message, string $url, ?int $exceptUserId = null): void
    {
        $this->send($people, new SupportNotice($type, $title, $message, $url), $exceptUserId);
    }

    /** @param  iterable<User>  $people */
    private function send(iterable $people, SupportNotice $notice, ?int $exceptUserId): void
    {
        $recipients = Collection::make($people)->filter(fn (User $u) => $u->getKey() !== $exceptUserId)->unique(fn (User $u) => $u->getKey())->values();

        if ($recipients->isEmpty()) {
            return;
        }

        try {
            Notification::send($recipients, $notice);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
