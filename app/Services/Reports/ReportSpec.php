<?php

namespace App\Services\Reports;

/**
 * What a person asked of one report: columns, filters, sort and grouping, all by key. Built only through fromInput(), which checks every key against the
 * report's whitelist and every value against its filter, so a ReportSpec that exists is a safe one.
 */
final class ReportSpec
{
    public const MAX_COLUMNS = 24;

    /**
     * @param  list<string>  $columns
     * @param  array<string, string>  $filters
     * @param  'asc'|'desc'  $direction
     */
    private function __construct(
        public readonly string $report,
        public readonly array $columns,
        public readonly array $filters,
        public readonly string $sort,
        public readonly string $direction,
        public readonly ?string $group,
    ) {}

    /**
     * @param  array<string, mixed>  $input  usually the query string or a stored spec
     *
     * @throws InvalidReportSpec
     */
    public static function fromInput(ReportDefinition $definition, array $input): self
    {
        $columns = self::list($input['columns'] ?? []);

        if ($columns === []) {
            $columns = $definition->defaultColumns();
        }

        if (count($columns) > self::MAX_COLUMNS) {
            throw new InvalidReportSpec('That is more columns than a report can hold.');
        }

        foreach ($columns as $key) {
            if ($definition->column($key) === null) {
                throw new InvalidReportSpec('This report has no column called "'.mb_substr($key, 0, 40).'".');
            }
        }

        $columns = array_values(array_unique($columns));

        $group = $input['group'] ?? null;
        $group = is_string($group) && $group !== '' ? $group : null;

        if ($group !== null && ! ($definition->column($group)?->groupable ?? false)) {
            throw new InvalidReportSpec('This report cannot be grouped by "'.mb_substr($group, 0, 40).'".');
        }

        [$defaultSort, $defaultDirection] = $definition->defaultSort();
        $sort = $input['sort'] ?? $defaultSort;
        $sort = is_string($sort) && $sort !== '' ? $sort : $defaultSort;

        if ($definition->column($sort) === null || ! $definition->column($sort)->sortable) {
            throw new InvalidReportSpec('This report cannot be sorted by "'.mb_substr($sort, 0, 40).'".');
        }

        $direction = ($input['direction'] ?? $defaultDirection) === 'desc' ? 'desc' : 'asc';

        $filters = [];
        $given = $input['filters'] ?? [];

        if (! is_array($given)) {
            throw new InvalidReportSpec('The filters were not understood.');
        }

        foreach ($given as $key => $value) {
            if (! is_string($key) || ! is_scalar($value)) {
                throw new InvalidReportSpec('The filters were not understood.');
            }

            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            $filter = $definition->filter($key);

            if ($filter === null) {
                throw new InvalidReportSpec('This report has no filter called "'.mb_substr($key, 0, 40).'".');
            }

            $filters[$key] = self::checked($filter, $value);
        }

        return new self($definition->key(), $columns, $filters, $sort, $direction, $group);
    }

    /** @return array<string, mixed> what is stored in a saved report */
    public function toArray(): array
    {
        return ['columns' => $this->columns, 'filters' => $this->filters, 'sort' => $this->sort, 'direction' => $this->direction, 'group' => $this->group];
    }

    /** @return array<string, mixed> the query string that reproduces this spec in the builder */
    public function toQuery(): array
    {
        return array_filter($this->toArray(), fn ($v) => $v !== null && $v !== [] && $v !== '');
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : '', $value), fn ($v) => $v !== ''));
    }

    /** @throws InvalidReportSpec */
    private static function checked(ReportFilter $filter, string $value): string
    {
        return match ($filter->kind) {
            'text' => mb_substr($value, 0, 60),
            'enum' => array_key_exists($value, $filter->options) ? $value : throw new InvalidReportSpec('"'.$filter->label.'" has no such choice.'),
            'from', 'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))
                ? $value : throw new InvalidReportSpec('"'.$filter->label.'" needs a date written year-month-day.'),
            'flag' => in_array($value, ['1', 'on', 'true'], true) ? '1' : throw new InvalidReportSpec('"'.$filter->label.'" is a tick box.'),
            default => throw new InvalidReportSpec('The filters were not understood.'),
        };
    }
}
