<?php

declare(strict_types=1);

namespace App\Services\Import\Reading;

use Generator;

/** A file as a table: one header row and then data rows. Streams: never holds the whole file in memory. */
interface TableReader
{
    /** @return list<string> the header cells, trimmed */
    public function headers(): array;

    /**
     * The data rows after the header, skipping blank ones, keyed by their row number in the file (the header is row 1 when it is the first line).
     *
     * @return Generator<int, list<string>>
     */
    public function rows(): Generator;

    /**
     * Things worth telling the person that are not errors (for example that formula cells were read as their saved values). Complete once rows() has been consumed.
     *
     * @return list<string>
     */
    public function notes(): array;
}
