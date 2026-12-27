<?php

declare(strict_types=1);

namespace App\Services\Governance;

use RuntimeException;

/** A governance action that the rules do not allow, with a reason the person can read. */
class GovernanceRefused extends RuntimeException {}
