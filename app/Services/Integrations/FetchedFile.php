<?php

declare(strict_types=1);

namespace App\Services\Integrations;

/** A file a source fetched into a temporary path. The caller deletes it. */
final class FetchedFile
{
    public function __construct(public readonly string $path, public readonly string $name, public readonly int $bytes) {}
}
