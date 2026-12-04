<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * EA-4 (E-03, E-06): says plainly how mail will leave, so a deploy log shows it. Prints the transport and the sender (never a password or a
 * host login). Exits with an error under the `log` or `array` transport in production, where nothing reaches a person.
 */
class MailCheck extends Command
{
    protected $signature = 'assets:mail-check';

    protected $description = 'Print the mail transport and sender in force; fail when mail goes nowhere in production.';

    public function handle(): int
    {
        $mailer = (string) config('mail.default');
        $from = (string) config('mail.from.address');
        $timeout = config("mail.mailers.{$mailer}.timeout");

        $this->line("transport: {$mailer}".($timeout !== null ? " (timeout {$timeout}s)" : ''));
        $this->line('sender:    '.$from);

        if (in_array($mailer, ['log', 'array'], true) && app()->isProduction()) {
            $this->error('Mail is set to "'.$mailer.'": order e-mails, guest links and sign-in codes reach nobody (they are written to the log). Set MAIL_MAILER on the host.');

            return self::FAILURE;
        }

        if (str_ends_with($from, '@example.com')) {
            $this->warn('The sender is an example.com address.');
        }

        return self::SUCCESS;
    }
}
