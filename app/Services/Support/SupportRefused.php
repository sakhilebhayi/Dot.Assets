<?php

declare(strict_types=1);

namespace App\Services\Support;

use RuntimeException;

/** A support action that the rules do not allow, with a reason the person can read. */
class SupportRefused extends RuntimeException {}
