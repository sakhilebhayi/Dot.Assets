<?php

declare(strict_types=1);

namespace App\Services\Verification;

use RuntimeException;

/** One scan that cannot be stored, with a short machine reason the device can show and keep. */
class InvalidScan extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
