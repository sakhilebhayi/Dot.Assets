<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Operations\Availability;
use App\Services\Support\SupportCalls;
use Carbon\CarbonImmutable;

/**
 * Trends over time for the dashboards (spec section 46): the last twelve calendar months of a few real counts, each shown as bars that are also a table (the same chart the
 * rest of the dashboards use). A series is offered only to a person who may see what it counts, and the register's department and cost-centre scope applies to the assets
 * series as it does everywhere else. Availability is the platform's own record and is shown only where heartbeats exist.
 */
class Trends
{
    public function __construct(private readonly AccessResolver $access, private readonly Availability $availability) {}

    /**
     * @return list<array{title: string, unit: string, group: string, rows: list<array{label: string, value: float|int, shown: string}>}>
     */
    public function for(User $user, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $months = $this->months($now);
        $series = [];

        if ($this->access->can($user, Permission::AssetsView)) {
            $counts = $this->perMonth($this->access->limitAssets(Asset::query(), $user), $months, 'created_at');
            $series[] = $this->series('Assets added each month', 'Assets', $months, $counts);
        }

        if ($this->access->can($user, Permission::SupportView)) {
            $counts = $this->perMonth(app(SupportCalls::class)->visibleTo($user), $months, 'created_at');
            $series[] = $this->series('Support calls logged each month', 'Calls', $months, $counts);
        }

        if ($this->access->can($user, Permission::OperationsView) && $this->availability->hasProbes()) {
            $rows = [];

            foreach ($this->availability->monthly(12, $now) as $m) {
                if ($m['percent'] !== null) {
                    $rows[] = ['label' => $m['month'], 'value' => max(0, $m['percent'] - 90), 'shown' => rtrim(rtrim(number_format($m['percent'], 3), '0'), '.').'% (bars start at 90%)'];
                }
            }

            if ($rows !== []) {
                $series[] = ['title' => 'Availability each month', 'unit' => 'Available', 'group' => 'Month', 'rows' => $rows];
            }
        }

        return $series;
    }

    /** @return list<CarbonImmutable> the first day of each of the last twelve months, oldest first */
    private function months(CarbonImmutable $now): array
    {
        $out = [];

        for ($i = 11; $i >= 0; $i--) {
            $out[] = $now->startOfMonth()->subMonthsNoOverflow($i);
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<*>  $query
     * @param  list<CarbonImmutable>  $months
     * @return array<string, int>
     */
    private function perMonth($query, array $months, string $column): array
    {
        $counts = [];
        $first = $months[0];

        foreach ($query->where($column, '>=', $first)->pluck($column) as $at) {
            $key = CarbonImmutable::parse($at)->format('Y-m');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param  list<CarbonImmutable>  $months
     * @param  array<string, int>  $counts
     * @return array{title: string, unit: string, group: string, rows: list<array{label: string, value: int, shown: string}>}
     */
    private function series(string $title, string $unit, array $months, array $counts): array
    {
        return ['title' => $title, 'unit' => $unit, 'group' => 'Month', 'rows' => array_map(fn (CarbonImmutable $m) => ['label' => $m->format('Y-m'), 'value' => $counts[$m->format('Y-m')] ?? 0, 'shown' => (string) ($counts[$m->format('Y-m')] ?? 0)], $months)];
    }
}
