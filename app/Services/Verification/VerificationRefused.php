<?php

declare(strict_types=1);

namespace App\Services\Verification;

use RuntimeException;

/** A verification step the rules do not allow (wrong state, nobody assigned, open discrepancies). The message is safe to show the person. */
class VerificationRefused extends RuntimeException {}
