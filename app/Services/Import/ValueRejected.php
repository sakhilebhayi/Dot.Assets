<?php

namespace App\Services\Import;

use RuntimeException;

/** A cell that cannot be read as what its column needs. The message completes the sentence "The value ...". */
class ValueRejected extends RuntimeException {}
