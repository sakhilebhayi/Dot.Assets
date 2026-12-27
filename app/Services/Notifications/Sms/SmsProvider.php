<?php

declare(strict_types=1);

namespace App\Services\Notifications\Sms;

/**
 * What an SMS provider has to do (spec sections 30 and 32): send one short message to one number. The platform asks for nothing else, so any provider can be put
 * behind it by writing one class and naming it in config('assets.sms.driver'). No provider has been chosen: the driver is "none" until the owner decides.
 */
interface SmsProvider
{
    /** @throws SmsFailed when the provider did not accept the message */
    public function send(string $to, string $text): void;
}
