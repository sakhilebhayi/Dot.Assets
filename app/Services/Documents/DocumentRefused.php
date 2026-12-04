<?php

namespace App\Services\Documents;

use RuntimeException;

/** A document action that was turned away, with the reason a person can read. */
class DocumentRefused extends RuntimeException {}
