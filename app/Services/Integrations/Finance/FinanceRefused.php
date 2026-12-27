<?php

declare(strict_types=1);

namespace App\Services\Integrations\Finance;

use RuntimeException;

/** Equipment from Dot.Finance cannot be registered now. The message says why, in words for the person waiting. */
class FinanceRefused extends RuntimeException {}
