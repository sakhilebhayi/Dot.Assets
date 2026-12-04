<?php

declare(strict_types=1);

namespace App\Services\Access;

use RuntimeException;

/** A decision that the rules do not allow (own request, no right, already decided). The message is safe to show the person. */
class ApprovalRefused extends RuntimeException {}
