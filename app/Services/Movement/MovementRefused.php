<?php

declare(strict_types=1);

namespace App\Services\Movement;

use RuntimeException;

/** A movement step that was turned down, with the reason a person can read (and, for a request, the reason for each asset that stopped it). */
class MovementRefused extends RuntimeException
{
    /** @param  array<string, string>  $assets  asset number => why it cannot be moved */
    public function __construct(string $message, public readonly array $assets = [])
    {
        parent::__construct($message);
    }
}
