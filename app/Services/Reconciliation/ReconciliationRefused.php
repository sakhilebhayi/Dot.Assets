<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use RuntimeException;

/** A reconciliation step the rules do not allow (a signed-off run, a missing input, an open case). The message is safe to show the person. */
class ReconciliationRefused extends RuntimeException {}
