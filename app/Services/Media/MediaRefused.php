<?php

namespace App\Services\Media;

use RuntimeException;

/** A picture or document that was turned away, with the reason a person can read. */
class MediaRefused extends RuntimeException {}
