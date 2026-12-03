<?php

use Illuminate\Support\Facades\Schedule;

// Scheduled commands are added here with the feature that needs them. Each one must be classified in tests/Feature/EssentialCronTest.php:
// essential (it sends mail or settles something, so it keeps running under the essential-only cron order) or paused.

// P6: warnings and breaches of the support service levels, and the auto-close of resolved calls nobody answered. It notifies, so it is essential.
Schedule::command('assets:support-evaluate')->everyFiveMinutes()->withoutOverlapping(10)->description('Support service levels');
