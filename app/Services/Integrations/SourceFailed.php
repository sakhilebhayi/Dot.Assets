<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use RuntimeException;

/** A fetch that did not work, with a sentence that is safe to show (it never holds a password, a key or a token). */
class SourceFailed extends RuntimeException {}
