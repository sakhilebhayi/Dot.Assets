<?php

declare(strict_types=1);

namespace App\Services\Condition;

use RuntimeException;

/** An assessment or a setting that was turned down, with the reason a person can read. */
class ConditionRefused extends RuntimeException {}
