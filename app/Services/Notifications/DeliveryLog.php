<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationDelivery;
use App\Models\User;
use App\Notifications\AssetsNotification;
use App\Support\OperatorAlert;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Throwable;

/**
 * Records every delivery attempt of a notice (who, which kind, which channel, whether it worked), never its text, so a failure can be seen. A notice that failed
 * is also a critical alert (e-mailed to ASSETS_ALERT_EMAIL, at most once an hour for the same kind). Writing the log must never break the sending of the notice.
 */
class DeliveryLog
{
    public function sent(NotificationSent $event): void
    {
        $this->write($event->notification, $event->notifiable, $event->channel, 'sent', null);
    }

    public function failed(NotificationFailed $event): void
    {
        $error = isset($event->data['exception']) && $event->data['exception'] instanceof Throwable ? class_basename($event->data['exception']) : 'unknown';
        $this->write($event->notification, $event->notifiable, $event->channel, 'failed', $error);

        if ($event->notification instanceof AssetsNotification) {
            OperatorAlert::raise('A notice failed to send', 'A "'.$event->notification->type().'" notice failed on the "'.$event->channel.'" channel ('.$error.'). See the notification log.');
        }
    }

    private function write(mixed $notification, mixed $notifiable, string $channel, string $status, ?string $error): void
    {
        if (! $notification instanceof AssetsNotification) {
            return;
        }

        try {
            NotificationDelivery::query()->create([
                'organisation_id' => $notification->organisationId,
                'user_id' => $notifiable instanceof User ? $notifiable->getKey() : null,
                'type' => $notification->type(),
                'channel' => $channel,
                'status' => $status,
                'error' => $error,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
