<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\Permission;
use BackedEnum;
use Illuminate\Database\Query\Builder;

/**
 * One report of the catalogue, as code: the table it reads, the joins, and the whitelisted columns and filters. Nothing a person types ever becomes SQL:
 * they choose among the keys defined here. The runner adds the organisation condition and the role scope, so a definition cannot forget them.
 */
abstract class ReportDefinition
{
    /** @var array<string, ReportColumn>|null */
    private ?array $columnMap = null;

    /** @var array<string, ReportFilter>|null */
    private ?array $filterMap = null;

    abstract public function key(): string;

    abstract public function label(): string;

    abstract public function description(): string;

    /** The heading it sits under in the catalogue. */
    abstract public function section(): string;

    /** Who may run it: the permission that already guards the same data elsewhere in the app. */
    abstract public function viewPermission(): Permission;

    /** A second permission the export needs on top of reports.export, where the module has its own export right. */
    public function exportPermission(): ?Permission
    {
        return null;
    }

    /** The base table with its alias, for example `assets as a`. */
    abstract public function from(): string;

    /** The alias of the base table (it carries organisation_id). */
    abstract public function alias(): string;

    abstract public function joins(Builder $query): void;

    /** A column that is unique per row and used to keep paging stable, for example `a.id`. */
    abstract public function idExpr(): string;

    /**
     * The SQL expression holding the asset each row belongs to, or null when the data is not about one asset. A person whose roles cover only some
     * departments or cost centres sees only the rows of assets inside them; for data with no asset they see nothing.
     */
    public function assetExpr(): ?string
    {
        return null;
    }

    /**
     * Conditions that always apply (for example "not archived"), given the filters the person ticked so a filter can lift one.
     *
     * @param  array<string, string>  $filters
     */
    public function baseCondition(Builder $query, array $filters): void {}

    /** @return list<ReportColumn> */
    abstract protected function defineColumns(): array;

    /** @return list<ReportFilter> */
    abstract protected function defineFilters(): array;

    /** @return list<string> */
    abstract public function defaultColumns(): array;

    /** @return array{0: string, 1: 'asc'|'desc'} */
    abstract public function defaultSort(): array;

    /** @return array<string, ReportColumn> */
    public function columns(): array
    {
        if ($this->columnMap === null) {
            $this->columnMap = [];

            foreach ($this->defineColumns() as $column) {
                $this->columnMap[$column->key] = $column;
            }
        }

        return $this->columnMap;
    }

    public function column(string $key): ?ReportColumn
    {
        return $this->columns()[$key] ?? null;
    }

    /** @return array<string, ReportFilter> */
    public function filters(): array
    {
        if ($this->filterMap === null) {
            $this->filterMap = [];

            foreach ($this->defineFilters() as $filter) {
                $this->filterMap[$filter->key] = $filter;
            }
        }

        return $this->filterMap;
    }

    public function filter(string $key): ?ReportFilter
    {
        return $this->filters()[$key] ?? null;
    }

    /**
     * Join a table that belongs to an organisation, only to rows of the SAME organisation as the base row.
     *
     * @param  'left'|'inner'  $type
     */
    protected function join(Builder $query, string $table, string $alias, string $on, string $type = 'left'): void
    {
        $base = $this->alias();
        $method = $type === 'inner' ? 'join' : 'leftJoin';
        $query->{$method}("{$table} as {$alias}", function ($join) use ($alias, $on, $base): void {
            $join->whereRaw($on)->whereRaw("{$alias}.organisation_id = {$base}.organisation_id");
        });
    }

    /** Join the users table (people are not owned by an organisation, so there is no organisation condition). */
    protected function joinUser(Builder $query, string $alias, string $on): void
    {
        $query->leftJoin("users as {$alias}", function ($join) use ($on): void {
            $join->whereRaw($on);
        });
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     * @return array<string, string>
     */
    protected function enumOptions(string $enum): array
    {
        $options = [];

        foreach ($enum::cases() as $case) {
            $options[(string) $case->value] = method_exists($case, 'label') ? (string) $case->label() : ucfirst(str_replace('_', ' ', (string) $case->value));
        }

        return $options;
    }
}
