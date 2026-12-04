<?php

declare(strict_types=1);

namespace App\Services\Automation;

use RuntimeException;

/** An automation action that was turned away, with the reason a person can read. */
class AutomationRefused extends RuntimeException {}
