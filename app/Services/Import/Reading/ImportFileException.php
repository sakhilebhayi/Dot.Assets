<?php

declare(strict_types=1);

namespace App\Services\Import\Reading;

use RuntimeException;

/** A file that cannot be read at all (wrong type, too large, damaged, unsafe). The message is written for the person who uploaded it. */
class ImportFileException extends RuntimeException {}
