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
    'essential' => [
        'assets:support-evaluate',
    ],
];
