<?php

declare(strict_types=1);

namespace App\Services\Reports;

/**
 * One column a report may show, sort by or group by. `expr` is SQL written in code, never taken from a request; a request names a column only by its
 * `key`, and the key must be one of the report's own.
 */
final class ReportColumn
{
    /**
     * @param  'text'|'number'|'money'|'date'|'datetime'|'enum'|'bool'  $type
     * @param  array<string, string>  $options  for `enum`: stored value => label
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $expr,
        public readonly string $type = 'text',
        public readonly bool $groupable = false,
        public readonly bool $sums = false,
        public readonly array $options = [],
        public readonly bool $sortable = true,
    ) {}

    public function isNumeric(): bool
    {
        return in_array($this->type, ['number', 'money'], true);
    }
}
