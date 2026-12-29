<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

// Scheduled commands are added here with the feature that needs them. Each one must be classified in tests/Feature/EssentialCronTest.php:
// essential (it sends mail or settles something, so it keeps running under the essential-only cron order) or paused.

// P9. The heartbeat is kept on under the essential-only order (its name matches dot_cron.always): it is the record availability is computed from.
Schedule::command('assets:heartbeat')->everyFiveMinutes()->withoutOverlapping(10)->description('Availability heartbeat');
// P9: these four send notices or e-mail, so they are essential. (Maintenance work orders are made by the first, which then tells the people who plan maintenance.)
Schedule::command('assets:due-notices')->dailyAt('06:00')->withoutOverlapping(30)->description('Maintenance due and overdue movements');
Schedule::command('assets:storage-check')->dailyAt('06:30')->withoutOverlapping(10)->description('Storage quota warnings');
Schedule::command('assets:notifications-digest')->dailyAt('07:00')->withoutOverlapping(30)->description('Daily digest of heads-ups');
Schedule::command('assets:notifications-digest --held')->everyFifteenMinutes()->withoutOverlapping(30)->description('Heads-ups held during quiet hours');
Schedule::command('assets:reports-deliver')->hourly()->withoutOverlapping(30)->description('Scheduled reports');
// P10: the automation rules (spec section 44). They send notices and make draft reviews, so the command is essential; a rule speaks once per period.
Schedule::command('assets:automation-run')->hourly()->withoutOverlapping(30)->description('Automation rules');
// Digital office, O5: due maintenance, late support calls and waiting approvals, sent to each company's InfoDot office every hour.
Schedule::command('assets:report-activity')->hourlyAt(23)->withoutOverlapping(30)->onOneServer()->description('Report to the InfoDot office');
// P9: these three send nothing, so they are paused under the essential-only order. That is an owner decision with a one-line switch (DOT_CRON_ESSENTIAL_ONLY=false):
// without the backup there is no copy of the database between deploys, and without the prune nothing is ever deleted (retention periods default to 0).
// The application's own backup knows SQLite only; on any other database the server's daily backup is the one that counts.
Schedule::command('assets:backup')->dailyAt('02:10')->withoutOverlapping(60)->when(fn () => DB::connection()->getDriverName() === 'sqlite')->description('Database backup and restore test');
Schedule::command('assets:capacity-snapshot')->dailyAt('02:40')->withoutOverlapping(30)->description('Capacity snapshot');
Schedule::command('assets:retention-prune')->dailyAt('03:30')->withoutOverlapping(60)->description('Retention prune');

// P6: warnings and breaches of the support service levels, and the auto-close of resolved calls nobody answered. It notifies, so it is essential.
Schedule::command('assets:support-evaluate')->everyFiveMinutes()->withoutOverlapping(10)->description('Support service levels');

// P11: webhook deliveries and retries. It sends data out of the platform on events people chose, so it is essential (an endpoint is off until its owner switches it on).
Schedule::command('assets:webhooks-deliver')->everyFiveMinutes()->withoutOverlapping(10)->description('Webhook deliveries');
// P11: scheduled import sources. All off until an owner sets one up and switches it on; each tells the person it runs as when a file is ready, so the command is essential.
Schedule::command('assets:sources-run')->hourly()->withoutOverlapping(30)->description('Scheduled import sources');
