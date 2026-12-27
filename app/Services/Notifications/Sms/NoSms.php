<?php

declare(strict_types=1);

namespace App\Services\Notifications\Sms;

/** The default: there is no SMS provider, so nothing can be sent and nobody is offered SMS. */
class NoSms implements SmsProvider
{
    public function send(string $to, string $text): void
    {
        throw new SmsFailed('No SMS provider is set up.');
    }
}
