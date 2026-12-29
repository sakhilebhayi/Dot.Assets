<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Support\Cents;
use App\Support\CurrentOrganisation;
use App\Support\Like;
use Generator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Runs a validated ReportSpec. This is the only place a report becomes SQL, and it adds the two conditions no definition may leave out: the current
 * organisation, and the role scope (a person confined to a department or cost centre sees only the rows of assets inside it; for data that is not about
 * an asset they see nothing unless a role of theirs covers the whole organisation). Values are bound, keys come from code.
 */
class ReportRunner
{
    public const PAGE_SIZE = 50;

    public const CHUNK = 1000;

    /** The most groups one grouped report lists. */
    public const MAX_GROUPS = 500;

    public function __construct(private readonly AccessResolver $access) {}

    public function canRun(User $user, ReportDefinition $definition): bool
    {
        return CurrentOrganisation::id() !== null && $this->access->can($user, $definition->viewPermission());
    }

    public function canExport(User $user, ReportDefinition $definition): bool
    {
        return $this->canRun($user, $definition)
            && $this->access->can($user, Permission::ReportsExport)
            && ($definition->exportPermission() === null || $this->access->can($user, $definition->exportPermission()));
    }

    /**
     * One page of rows, already formatted for the screen.
     *
     * @return array{rows: list<list<string>>, total: int, pages: int, page: int}
     */
    public function page(ReportDefinition $definition, ReportSpec $spec, User $user, int $page): array
    {
        $query = $this->base($definition, $spec, $user);
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($page, $pages));

        $rows = $this->ordered($this->selected($query, $definition, $spec), $definition, $spec)->forPage($page, self::PAGE_SIZE)->get();

        return ['rows' => $this->formatRows($definition, $spec, $rows, false), 'total' => $total, 'pages' => $pages, 'page' => $page];
    }

    /**
     * The totals of the columns that add up, over every row the filters leave (not only the page shown).
     *
     * @return array{count: int, sums: array<string, string>}
     */
    public function totals(ReportDefinition $definition, ReportSpec $spec, User $user): array
    {
        $query = $this->base($definition, $spec, $user);
        $select = ['count(*) as n'];
        $summed = [];

        foreach ($spec->columns as $key) {
            $column = $definition->column($key);

            if ($column !== null && $column->sums) {
                $select[] = "sum({$column->expr}) as s_{$key}";
                $summed[$key] = $column;
            }
        }

        $row = (array) $query->selectRaw(implode(', ', $select))->first();
        $sums = [];

        foreach ($summed as $key => $column) {
            $sums[$key] = $this->format($column, $row['s_'.$key] ?? 0, false);
        }

        return ['count' => (int) ($row['n'] ?? 0), 'sums' => $sums];
    }

    /**
     * The groups of a grouped report: the group's label, how many rows, and the sum of each column that adds up.
     *
     * @return array{label: string, headers: list<string>, rows: list<array{label: string, count: int, sums: list<string>, numbers: list<int|float>, raw: string}>, truncated: bool}
     */
    public function grouped(ReportDefinition $definition, ReportSpec $spec, User $user): array
    {
        $group = $definition->column((string) $spec->group);

        if ($group === null) {
            return ['label' => '', 'headers' => [], 'rows' => [], 'truncated' => false];
        }

        $query = $this->base($definition, $spec, $user);
        $select = ["{$group->expr} as g", 'count(*) as n'];
        $summed = [];

        foreach ($spec->columns as $key) {
            $column = $definition->column($key);

            if ($column !== null && $column->sums && $key !== $spec->group) {
                $select[] = "sum({$column->expr}) as s_{$key}";
                $summed[$key] = $column;
            }
        }

        $rows = $query->selectRaw(implode(', ', $select))->groupByRaw($group->expr)->orderByDesc('n')->orderByRaw($group->expr)->limit(self::MAX_GROUPS + 1)->get();
        $truncated = $rows->count() > self::MAX_GROUPS;
        $out = [];

        foreach ($rows->take(self::MAX_GROUPS) as $row) {
            $row = (array) $row;
            $out[] = [
                'label' => $row['g'] === null ? '(none)' : $this->format($group, $row['g'], false),
                'raw' => (string) ($row['g'] ?? ''),
                'count' => (int) $row['n'],
                'sums' => array_map(fn (ReportColumn $c, string $k) => $this->format($c, $row['s_'.$k] ?? 0, false), array_values($summed), array_keys($summed)),
                'numbers' => array_map(fn (string $k) => is_numeric($row['s_'.$k] ?? null) ? $row['s_'.$k] + 0 : 0, array_keys($summed)),
            ];
        }

        return ['label' => $group->label, 'headers' => array_values(array_map(fn (ReportColumn $c) => $c->label, $summed)), 'rows' => $out, 'truncated' => $truncated];
    }

    /**
     * Every row for an export or a print page, a chunk at a time so memory stays flat whatever the size. Cells are typed (numbers stay numbers).
     *
     * @return Generator<int, list<int|float|string>>
     */
    public function stream(ReportDefinition $definition, ReportSpec $spec, User $user, int $limit): Generator
    {
        $query = $this->ordered($this->selected($this->base($definition, $spec, $user), $definition, $spec), $definition, $spec);
        $written = 0;

        for ($page = 1; $written < $limit; $page++) {
            $rows = (clone $query)->forPage($page, self::CHUNK)->get();

            if ($rows->isEmpty()) {
                return;
            }

            foreach ($rows as $row) {
                if ($written++ >= $limit) {
                    return;
                }

                $row = (array) $row;
                $cells = [];

                foreach ($spec->columns as $key) {
                    $column = $definition->column($key);
                    $cells[] = $column === null ? '' : $this->typed($column, $row[$key] ?? null);
                }

                yield $cells;
            }
        }
    }

    /** @return list<string> the column labels of a spec, in order */
    public function headers(ReportDefinition $definition, ReportSpec $spec): array
    {
        return array_map(fn (string $key) => (string) $definition->column($key)?->label, $spec->columns);
    }

    /** How a value reads on screen ($plain false) or in a file ($plain true: no thousands separators or currency sign). */
    public function format(ReportColumn $column, mixed $value, bool $plain): string
    {
        if ($value === null) {
            return '';
        }

        return match ($column->type) {
            'money' => $plain ? number_format((float) $value / 100, 2, '.', '') : Cents::format((int) round((float) $value)),
            'number' => is_numeric($value) ? (string) ($value + 0) : (string) $value,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN) || $value === 't' ? 'Yes' : 'No',
            'enum' => $column->options[(string) $value] ?? (string) $value,
            'date' => substr((string) $value, 0, 10),
            'datetime' => $this->when((string) $value),
            default => (string) $value,
        };
    }

    private function typed(ReportColumn $column, mixed $value): int|float|string
    {
        if ($value === null) {
            return '';
        }

        return match ($column->type) {
            'money' => round((float) $value / 100, 2),
            'number' => is_numeric($value) ? $value + 0 : (string) $value,
            default => $this->format($column, $value, true),
        };
    }

    private function when(string $value): string
    {
        try {
            return Carbon::parse($value, 'UTC')->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i');
        } catch (\Throwable) {
            return $value;
        }
    }

    private function base(ReportDefinition $definition, ReportSpec $spec, User $user): Builder
    {
        $query = DB::table($definition->from());
        $organisation = CurrentOrganisation::id();

        if ($organisation === null || ! $this->canRun($user, $definition)) {
            return $query->whereRaw('1 = 0');
        }

        $definition->joins($query);
        $query->where($definition->alias().'.organisation_id', $organisation);

        // A role that covers the whole organisation sees every row; any other sees only rows of assets inside its department or cost centre,
        // and nothing at all in data that is not about an asset.
        if (! $this->access->canAcrossOrganisation($user, $definition->viewPermission())) {
            $asset = $definition->assetExpr();

            if ($asset === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn($asset, $this->access->limitAssets(Asset::query(), $user, $definition->viewPermission())->select('assets.id'));
            }
        }

        $definition->baseCondition($query, $spec->filters);
        $this->applyFilters($query, $definition, $spec);

        return $query;
    }

    private function applyFilters(Builder $query, ReportDefinition $definition, ReportSpec $spec): void
    {
        foreach ($spec->filters as $key => $value) {
            $filter = $definition->filter($key);

            if ($filter === null) {
                continue;
            }

            match ($filter->kind) {
                'text' => $this->contains($query, $filter, $value),
                'enum' => $query->whereRaw("{$filter->exprs[0]} = ?", [ctype_digit($value) ? (int) $value : $value]),
                'from' => $query->whereRaw("{$filter->exprs[0]} >= ?", [$value]),
                'to' => $query->whereRaw("{$filter->exprs[0]} < ?", [Carbon::parse($value)->addDay()->toDateString()]),
                'flag' => $filter->predicate !== null ? $query->whereRaw('('.$filter->predicate.')') : null,
            };
        }
    }

    private function contains(Builder $query, ReportFilter $filter, string $value): void
    {
        $like = Like::contains($value);

        $query->where(function (Builder $where) use ($filter, $like): void {
            foreach ($filter->exprs as $expr) {
                $where->orWhereRaw("lower({$expr}) like ? escape '!'", [$like]);
            }
        });
    }

    private function selected(Builder $query, ReportDefinition $definition, ReportSpec $spec): Builder
    {
        $select = [];

        foreach ($spec->columns as $key) {
            $column = $definition->column($key);

            if ($column !== null) {
                $select[] = "{$column->expr} as ".$query->getGrammar()->wrap($key); // quoted: "condition" is a word of MariaDB's own
            }
        }

        return $query->selectRaw(implode(', ', $select));
    }

    private function ordered(Builder $query, ReportDefinition $definition, ReportSpec $spec): Builder
    {
        $column = $definition->column($spec->sort);

        if ($column !== null) {
            $query->orderByRaw($column->expr.' '.($spec->direction === 'desc' ? 'desc' : 'asc'));
        }

        return $query->orderByRaw($definition->idExpr().' asc');
    }

    /**
     * @param  iterable<object>  $rows
     * @return list<list<string>>
     */
    private function formatRows(ReportDefinition $definition, ReportSpec $spec, iterable $rows, bool $plain): array
    {
        $out = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $cells = [];

            foreach ($spec->columns as $key) {
                $column = $definition->column($key);
                $cells[] = $column === null ? '' : $this->format($column, $row[$key] ?? null, $plain);
            }

            $out[] = $cells;
        }

        return $out;
    }
}
