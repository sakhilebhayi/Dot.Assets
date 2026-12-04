<?php

declare(strict_types=1);

namespace App\Services\Notifications\Sms;

/** Keeps what it was asked to send, in memory, for tests and demonstrations. It sends nothing anywhere. */
class FakeSms implements SmsProvider
{
    /** @var list<array{to: string, text: string}> */
    public static array $sent = [];

    public static bool $fail = false;

    public function send(string $to, string $text): void
    {
        if (self::$fail) {
            throw new SmsFailed('The fake provider was told to fail.');
        }

        self::$sent[] = ['to' => $to, 'text' => $text];
    }

    public static function reset(): void
    {
        self::$sent = [];
        self::$fail = false;
    }
}
