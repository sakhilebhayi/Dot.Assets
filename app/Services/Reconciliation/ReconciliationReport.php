<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Enums\ExceptionStatus;
use App\Enums\Permission;
use App\Enums\ReconClass;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Models\RoleAssignment;
use App\Models\RollForwardLine;
use App\Support\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/** What the run pages read: counts from the data, the people who can be given a case, and the rows of the two CSV downloads. */
class ReconciliationReport
{
    /**
     * Counts of a run's cases by status, and by class among the ones still active.
     *
     * @return array{total: int, by_status: array<string, int>, active_by_class: array<string, int>, overdue: int, unassigned: int}
     */
    public function counts(ReconciliationRun $run): array
    {
        $byStatus = array_fill_keys(array_map(fn (ExceptionStatus $s) => $s->value, ExceptionStatus::cases()), 0);

        foreach (DB::table('reconciliation_exceptions')->where('run_id', $run->getKey())->selectRaw('status, count(*) as c')->groupBy('status')->get() as $row) {
            $byStatus[(string) $row->status] = (int) $row->c;
        }

        $active = [ExceptionStatus::Open->value, ExceptionStatus::Proposed->value];
        $byClass = [];

        foreach (DB::table('reconciliation_exceptions')->where('run_id', $run->getKey())->whereIn('status', $active)->selectRaw('class, count(*) as c')->groupBy('class')->get() as $row) {
            $byClass[(string) $row->class] = (int) $row->c;
        }

        $base = DB::table('reconciliation_exceptions')->where('run_id', $run->getKey())->whereIn('status', $active);

        return [
            'total' => array_sum($byStatus), 'by_status' => $byStatus, 'active_by_class' => $byClass,
            'overdue' => (clone $base)->whereNotNull('due_on')->where('due_on', '<', now()->toDateString())->count(),
            'unassigned' => (clone $base)->whereNull('owner_id')->count(),
        ];
    }

    /** Ages of the cases still active, in the buckets a manager reads. @return array<string, int> */
    public function aging(ReconciliationRun $run): array
    {
        $buckets = ['0 to 7 days' => 0, '8 to 30 days' => 0, '31 to 90 days' => 0, 'Over 90 days' => 0];
        $today = now()->startOfDay();

        foreach (DB::table('reconciliation_exceptions')->where('run_id', $run->getKey())->whereIn('status', [ExceptionStatus::Open->value, ExceptionStatus::Proposed->value])->selectRaw('date(created_at) as day, count(*) as c')->groupByRaw('date(created_at)')->get() as $row) {
            $age = (int) $today->diffInDays(Carbon::parse((string) $row->day)->startOfDay(), true);
            $key = $age <= 7 ? '0 to 7 days' : ($age <= 30 ? '8 to 30 days' : ($age <= 90 ? '31 to 90 days' : 'Over 90 days'));
            $buckets[$key] += (int) $row->c;
        }

        return $buckets;
    }

    /**
     * The cases of a run narrowed by the filters of the page (class, status, owner, overdue, text).
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<ReconciliationException>
     */
    public function exceptions(ReconciliationRun $run, array $filters): Builder
    {
        $class = ReconClass::tryFrom((string) ($filters['class'] ?? ''));
        $status = ExceptionStatus::tryFrom((string) ($filters['status'] ?? ''));
        $owner = (string) ($filters['owner'] ?? '');
        $q = trim((string) ($filters['q'] ?? ''));
        $order = "case class when '".implode("' then 0 when '", array_map(fn (ReconClass $c) => $c->value, array_filter(ReconClass::cases(), fn (ReconClass $c) => $c->severity() === 'crit')))."' then 0 else 1 end";

        return ReconciliationException::query()->where('run_id', $run->getKey())
            ->when($class, fn ($query) => $query->where('class', $class->value))
            ->when($status, fn ($query) => $query->where('status', $status->value), fn ($query) => $query->where('status', '!=', ExceptionStatus::Superseded->value))
            ->when($owner === 'none', fn ($query) => $query->whereNull('owner_id'))
            ->when(ctype_digit($owner), fn ($query) => $query->where('owner_id', (int) $owner))
            ->when(! empty($filters['overdue']), fn ($query) => $query->whereIn('status', [ExceptionStatus::Open->value, ExceptionStatus::Proposed->value])->whereNotNull('due_on')->where('due_on', '<', now()->toDateString()))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->whereRaw("lower(asset_number) like ? escape '\\'", ['%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q)).'%'])->orWhere('number', preg_match('/^(?:EX-?)?0*(\d+)$/i', $q, $m) === 1 ? (int) $m[1] : -1)))
            ->orderByRaw($order)->orderBy('number');
    }

    /** People who can be given a case: anyone whose role works on reconciliation for the whole organisation. @return array<int, string> */
    public function workers(): array
    {
        $out = [];

        foreach (RoleAssignment::query()->whereNull('department_id')->whereNull('cost_centre_id')->with('user:id,name')->get() as $assignment) {
            if ($assignment->role->scopeKind() === 'organisation' && $assignment->role->grants(Permission::ReconciliationWork) && $assignment->user !== null) {
                $out[$assignment->user->getKey()] = $assignment->user->name;
            }
        }

        asort($out);

        return $out;
    }

    /** @return list<string> */
    public function exceptionsHeader(): array
    {
        return ['Case', 'Kind', 'Status', 'Asset or number', 'Register amount', 'Finance amount', 'Difference', 'Match', 'Confidence', 'Owner', 'Due', 'Raised', 'Proposed resolution', 'Decision'];
    }

    /** @return LazyCollection<int, list<string>> */
    public function exceptionLines(ReconciliationRun $run): LazyCollection
    {
        return LazyCollection::make(function () use ($run) {
            $query = ReconciliationException::query()->where('run_id', $run->getKey())->with(['owner:id,name'])->orderBy('number');

            foreach ($query->lazyById(500, 'id') as $e) {
                yield [
                    $e->reference(), $e->class->label(), $e->status->label(), $e->asset_number,
                    $e->register_cents !== null ? Cents::plain($e->register_cents) : '', $e->finance_cents !== null ? Cents::plain($e->finance_cents) : '', $e->difference_cents !== null ? Cents::plain($e->difference_cents) : '',
                    (string) $e->match_layer, $e->confidence !== null ? (string) $e->confidence : '', $e->owner->name ?? '', $e->due_on?->toDateString() ?? '', $e->created_at->toDateString(),
                    $e->resolution?->label() ?? '', $e->decision_note ?? '',
                ];
            }
        });
    }

    /** @return list<string> */
    public function rollForwardHeader(): array
    {
        return ['Source', 'GL account', 'Asset class', 'Opening', 'Additions', 'Disposals', 'Depreciation', 'Closing', 'Expected closing', 'Variance', 'Statement carried into opening', 'Financial register', 'Asset register'];
    }

    /** @return LazyCollection<int, list<string>> */
    public function rollForwardLines(ReconciliationRun $run): LazyCollection
    {
        return LazyCollection::make(function () use ($run) {
            foreach (RollForwardLine::query()->where('run_id', $run->getKey())->orderBy('source')->orderBy('gl_account')->orderBy('asset_class')->lazyById(500, 'id') as $l) {
                yield [
                    $l->source === 'general_ledger' ? 'General ledger' : 'Annual statement', $l->gl_account, $l->asset_class, Cents::plain($l->opening_cents), Cents::plain($l->additions_cents), Cents::plain($l->disposals_cents),
                    Cents::plain($l->depreciation_cents), Cents::plain($l->closing_cents), Cents::plain($l->expected_closing_cents), Cents::plain($l->variance_cents),
                    $l->continuity_cents !== null ? Cents::plain($l->continuity_cents) : '', $l->finance_register_cents !== null ? Cents::plain($l->finance_register_cents) : '', $l->register_cents !== null ? Cents::plain($l->register_cents) : '',
                ];
            }
        });
    }
}
