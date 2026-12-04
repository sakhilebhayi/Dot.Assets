<?php

declare(strict_types=1);

namespace App\Services\Maintenance;

use RuntimeException;

/** A maintenance action that cannot be done, with the reason in words for the page. */
class MaintenanceRefused extends RuntimeException {}
