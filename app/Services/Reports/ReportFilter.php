<?php

declare(strict_types=1);

namespace App\Services\Reports;

/**
 * One filter a report offers. Like a column it is defined in code: the request supplies only a value, and the value is validated against the filter's kind
 * and bound as a parameter, never placed in the SQL.
 */
final class ReportFilter
{
    /**
     * @param  'text'|'enum'|'from'|'to'|'flag'  $kind  text: contains, in any of `exprs`; enum: equals one of `options`; from/to: a date bound on `exprs[0]`; flag: adds the fixed `predicate` when ticked
     * @param  list<string>  $exprs
     * @param  array<int|string, string>  $options  the stored value (a number is stored as an int key) => the words
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $kind,
        public readonly array $exprs = [],
        public readonly array $options = [],
        public readonly ?string $predicate = null,
    ) {}
}
