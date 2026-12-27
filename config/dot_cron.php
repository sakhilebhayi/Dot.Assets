<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name). Every scheduled
    // command must be classified by tests/Feature/EssentialCronTest.php as essential (it sends mail or settles something) or paused.
    //   assets:support-evaluate  warns people before a support call misses its target, tells them when it has, and closes resolved calls nobody answered
    //                            (in-app notices today; e-mail with the P9 notification engine). It only reads open calls through indexes.
    //   assets:due-notices          makes maintenance work orders that fell due and tells the people who plan maintenance; tells a requester their movement is overdue
    //   assets:storage-check        warns administrators when storage is at 80% and 95% of the quota
    //   assets:notifications-digest e-mails the daily digest to the people who chose it
    //   assets:reports-deliver      e-mails scheduled reports to the person who kept the schedule
    //   assets:automation-run       runs the automation rules that are due (a notice, or a draft quarterly review); each rule speaks once per day, week, month or quarter
    //   assets:webhooks-deliver     sends the webhook deliveries that are waiting, and their retries (an endpoint is off until its owner switches it on)
    //   assets:sources-run          fetches the scheduled import sources that are due and tells the person each runs as that a file is ready (every source is off until switched on)
    // Paused (they send nothing): assets:backup, assets:capacity-snapshot, assets:retention-prune. See docs/ops/backup-restore.md for what that means for backups.
    'essential' => [
        'assets:support-evaluate',
        'assets:due-notices',
        'assets:storage-check',
        'assets:notifications-digest',
        'assets:reports-deliver',
        'assets:automation-run',
        'assets:webhooks-deliver',
        'assets:sources-run',
        // Digital office, O5: tells each company's InfoDot office what waits in its register (it notifies the people there).
        'assets:report-activity',
    ],
];
