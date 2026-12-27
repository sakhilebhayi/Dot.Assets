<?php

declare(strict_types=1);

namespace App\Services\Import\Reading;

use Generator;

/**
 * CSV and text files: UTF-8 (with or without a byte-order mark) or Windows-1252, comma, semicolon, tab or pipe separated, quoted cells that hold line breaks.
 * Streams with fgetcsv. A cell above the limit refuses the file (a register has no cell that long, and one that does is not a register).
 */
class CsvReader implements TableReader
{
    private const DELIMITERS = [',', ';', "\t", '|'];

    /** @var list<string>|null */
    private ?array $headers = null;

    private int $headerRow = 1;

    private string $delimiter = ',';

    private bool $latin1 = false;

    private int $maxCell;

    private int $maxColumns;

    public function __construct(private readonly string $path)
    {
        $this->maxCell = (int) config('assets.import.max_cell_chars', 2000);
        $this->maxColumns = (int) config('assets.import.max_columns', 120);
        $this->prepare();
    }

    public function delimiter(): string
    {
        return $this->delimiter;
    }

    public function headers(): array
    {
        return $this->headers ?? [];
    }

    public function notes(): array
    {
        return $this->latin1 ? ['The file is not UTF-8, so it was read as Windows-1252. Check that accented letters look right.'] : [];
    }

    public function rows(): Generator
    {
        $handle = $this->open();
        $row = 0;

        try {
            while (($cells = fgetcsv($handle, 0, $this->delimiter, '"', '')) !== false) {
                $row++;

                if ($row <= $this->headerRow) {
                    continue;
                }

                if ($cells === [null] || $this->allBlank($cells)) {
                    continue;
                }

                yield $row => $this->clean($cells, $row);
            }
        } finally {
            fclose($handle);
        }
    }

    private function prepare(): void
    {
        $sample = (string) file_get_contents($this->path, false, null, 0, 65536);

        if (str_starts_with($sample, "\xEF\xBB\xBF")) {
            $sample = substr($sample, 3);
        }

        $this->latin1 = ! mb_check_encoding($sample, 'UTF-8') && $this->sampleEndsMidCharacter($sample) === false;
        $this->delimiter = $this->sniff($sample);

        $handle = $this->open();
        $row = 0;

        try {
            while (($cells = fgetcsv($handle, 0, $this->delimiter, '"', '')) !== false) {
                $row++;

                if ($cells === [null] || $this->allBlank($cells)) {
                    if ($row > 20) {
                        break;
                    }

                    continue;
                }

                $this->headerRow = $row;
                $this->headers = array_map(fn (string $h) => trim($h), $this->clean($cells, $row));

                return;
            }
        } finally {
            fclose($handle);
        }

        throw new ImportFileException('The file is empty: there is no header row.');
    }

    /** @return resource */
    private function open()
    {
        $handle = fopen($this->path, 'rb');

        if ($handle === false) {
            throw new ImportFileException('The file could not be opened.');
        }

        // Skip the byte-order mark if there is one.
        if (fread($handle, 3) !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        return $handle;
    }

    /**
     * @param  array<int, string|null>  $cells
     * @return list<string>
     */
    private function clean(array $cells, int $row): array
    {
        if (count($cells) > $this->maxColumns) {
            throw new ImportFileException("Row {$row} has more than {$this->maxColumns} columns. This does not look like a register.");
        }

        $out = [];

        foreach (array_values($cells) as $i => $cell) {
            $cell = (string) $cell;

            if (strlen($cell) > $this->maxCell * 4) {
                throw new ImportFileException('Row '.$row.', column '.($i + 1).' holds more than '.$this->maxCell.' characters. This does not look like a register.');
            }

            if ($this->latin1) {
                $cell = mb_convert_encoding($cell, 'UTF-8', 'Windows-1252');
            }

            if (mb_strlen($cell) > $this->maxCell) {
                throw new ImportFileException('Row '.$row.', column '.($i + 1).' holds more than '.$this->maxCell.' characters. This does not look like a register.');
            }

            $out[] = $cell;
        }

        return $out;
    }

    /** @param  array<int, string|null>  $cells */
    private function allBlank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== null && trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /** The separator that splits the first lines into the most cells outside quotes. */
    private function sniff(string $sample): string
    {
        $lines = array_slice(preg_split('/\r\n|\n|\r/', $sample) ?: [], 0, 8);
        $best = ',';
        $bestScore = 0;

        foreach (self::DELIMITERS as $candidate) {
            $score = 0;

            foreach ($lines as $line) {
                $score += substr_count((string) preg_replace('/"[^"]*"/', '', $line), $candidate);
            }

            if ($score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** A 64 kB sample can end in the middle of a multi-byte letter; that is not a reason to call the file Windows-1252. */
    private function sampleEndsMidCharacter(string $sample): bool
    {
        for ($cut = 1; $cut <= 3; $cut++) {
            if (strlen($sample) > $cut && mb_check_encoding(substr($sample, 0, -$cut), 'UTF-8')) {
                return true;
            }
        }

        return false;
    }
}
