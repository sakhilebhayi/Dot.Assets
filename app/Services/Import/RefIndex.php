<?php

declare(strict_types=1);

namespace App\Services\Import;

/**
 * An in-memory index of one kind of structure (departments, cost centres ...) so a row's "Finance" or "FIN" becomes an id without a query per row. A cell is
 * matched on the first column that knows it, in the order given (code, then name; employee number, then e-mail, then name). A name that two live rows share is
 * "ambiguous": the file must use a code instead.
 */
final class RefIndex
{
    /** @var array<string, array{id: int, archived: bool}|null> key => entry; null marks an ambiguous key */
    private array $entries = [];

    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    /** @param  list<string>  $columns the columns to match on, most specific first */
    public function __construct(private readonly array $columns) {}

    /** @param  iterable<object|array<string, mixed>>  $rows */
    public static function build(iterable $rows, array $columns): self
    {
        $index = new self($columns);

        foreach ($rows as $row) {
            $index->add((array) $row);
        }

        return $index;
    }

    /** @param  array<string, mixed>  $row id, archived_at and the match columns */
    public function add(array $row): void
    {
        $id = (int) $row['id'];
        $this->rows[$id] = $row;

        foreach ($this->columns as $column) {
            $key = Normaliser::key(isset($row[$column]) ? (string) $row[$column] : '');

            if ($key === '') {
                continue;
            }

            $slot = $column.'|'.$key;
            $entry = ['id' => $id, 'archived' => ($row['archived_at'] ?? null) !== null];

            // Two rows sharing a code or name make that key ambiguous (codes are unique in the database, names are not).
            if (! array_key_exists($slot, $this->entries)) {
                $this->entries[$slot] = $entry;
            } elseif ($this->entries[$slot] === null || $this->entries[$slot]['id'] !== $id) {
                $this->entries[$slot] = null;
            }
        }
    }

    /** @return array{0: 'ok'|'unknown'|'archived'|'ambiguous', 1: int|null} */
    public function find(string $cell): array
    {
        $key = Normaliser::key($cell);

        if ($key === '') {
            return ['unknown', null];
        }

        foreach ($this->columns as $column) {
            $slot = $column.'|'.$key;

            if (! array_key_exists($slot, $this->entries)) {
                continue;
            }

            $entry = $this->entries[$slot];

            if ($entry === null) {
                return ['ambiguous', null];
            }

            return [$entry['archived'] ? 'archived' : 'ok', $entry['id']];
        }

        return ['unknown', null];
    }

    /** @return array<string, mixed>|null */
    public function row(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }
}
