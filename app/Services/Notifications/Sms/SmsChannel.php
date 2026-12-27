<?php

declare(strict_types=1);

namespace App\Services\Notifications\Sms;

use App\Models\User;
use App\Notifications\AssetsNotification;

/** The "sms" notification channel: sends a notice's short text to the person's confirmed number. A failure is reported to the delivery log by the framework. */
class SmsChannel
{
    public function __construct(private readonly Sms $sms) {}

    public function send(object $notifiable, AssetsNotification $notification): void
    {
        $number = $notifiable instanceof User ? $this->sms->numberFor($notifiable) : null;

        if ($number === null) {
            return;
        }

        $this->sms->provider()->send($number, $notification->toSms());
    }
}
