<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * EA-8 O-2: a critical event used to reach one place, a log file nobody tails. This also e-mails the address in ASSETS_ALERT_EMAIL when there
 * is one, at most once an hour for the same subject so a failing job cannot flood a mailbox. It never throws: an alert that fails must not
 * fail the job that raised it. No customer data goes in (counts, kinds and ids only).
 */
class OperatorAlert
{
    public static function raise(string $subject, string $body): void
    {
        Log::critical($subject, ['detail' => $body]);

        $to = (string) config('assets.alerts.email', '');

        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        try {
            if (! Cache::add('operator-alert.'.sha1($subject), 1, now()->addHour())) {
                return;
            }

            Mail::raw($body."\n\nDot.Assets operator alert. Sent at most once an hour for the same subject.", fn ($m) => $m->to($to)->subject('[Dot.Assets] '.$subject));
        } catch (Throwable $e) {
            Log::warning('An operator alert could not be e-mailed.', ['error' => class_basename($e)]);
        }
    }
}
