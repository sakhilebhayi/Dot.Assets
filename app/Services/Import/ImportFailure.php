<?php

declare(strict_types=1);

namespace App\Services\Import;

use RuntimeException;

/** A batch that cannot go on, with a reason written for the person (never a stack trace). Nothing was written when this is thrown from an apply. */
class ImportFailure extends RuntimeException {}
