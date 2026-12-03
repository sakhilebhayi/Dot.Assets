<?php

// Scheduled commands are added here with the feature that needs them. Each one must be classified in tests/Feature/EssentialCronTest.php:
// essential (it sends mail or settles something, so it keeps running under the essential-only cron order) or paused.
