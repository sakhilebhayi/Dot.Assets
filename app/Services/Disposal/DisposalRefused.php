<?php

declare(strict_types=1);

namespace App\Services\Disposal;

use RuntimeException;

/** A disposal step that was turned down, with the reason a person can read. */
class DisposalRefused extends RuntimeException {}
