<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\ContractMetric;
use App\Enums\ContractStatus;
use App\Models\ContractServiceLevel;
use App\Models\SlaContract;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Support\SupportNumbers;
use App\Support\Cents;
use App\Support\Percent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Service contracts with suppliers (spec section 37): who, for how long, for what fee, what service levels they promise (response, resolution, availability)
 * and the credit owed when one is missed. A contract can point at one of the organisation's support service levels instead of repeating its targets. Money is
 * integer cents; percentages are basis points (9500 is 95%). A credit is a share of ONE month's fee.
 */
class Contracts
{
    public function __construct(private readonly SupportNumbers $numbers, private readonly AuditLog $audit) {}

    /**
     * @param  array<string, mixed>  $data  vendor, title, description, starts_on, ends_on, renewal_notice_days, monthly_fee (rand), sla_policy_id
     *
     * @throws GovernanceRefused
     */
    public function create(User $actor, array $data): SlaContract
    {
        $fields = $this->fields($data);

        return DB::transaction(function () use ($actor, $fields): SlaContract {
            $contract = SlaContract::query()->create($fields + ['reference' => $this->numbers->next(SupportNumbers::CONTRACT), 'status' => ContractStatus::Draft, 'manager_id' => $actor->getKey()]);
            $this->audit->record('contract.created', ['subject' => $contract, 'actor' => $actor, 'after' => ['reference' => $contract->reference, 'vendor' => $contract->vendor]]);

            return $contract;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws GovernanceRefused
     */
    public function update(SlaContract $contract, User $actor, array $data): SlaContract
    {
        return DB::transaction(function () use ($contract, $actor, $data): SlaContract {
            $locked = SlaContract::query()->lockForUpdate()->findOrFail($contract->getKey());

            if (in_array($locked->status, [ContractStatus::Expired, ContractStatus::Terminated], true)) {
                throw new GovernanceRefused('A contract that has ended cannot be changed.');
            }

            $locked->forceFill($this->fields($data))->save();
            $this->audit->record('contract.updated', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference]]);

            return $locked->refresh();
        });
    }

    /**
     * Replace the service levels. A row with no target is dropped.
     *
     * @param  array<string, array{target?: mixed, credit?: mixed, cap?: mixed}>  $levels  keyed by metric, percentages in percent (95 or 99.5)
     *
     * @throws GovernanceRefused
     */
    public function setLevels(SlaContract $contract, User $actor, array $levels): void
    {
        DB::transaction(function () use ($contract, $actor, $levels): void {
            $locked = SlaContract::query()->lockForUpdate()->findOrFail($contract->getKey());

            if (in_array($locked->status, [ContractStatus::Expired, ContractStatus::Terminated], true)) {
                throw new GovernanceRefused('A contract that has ended cannot be changed.');
            }

            $rows = [];

            foreach (ContractMetric::cases() as $metric) {
                $row = $levels[$metric->value] ?? [];

                if (! isset($row['target']) || trim((string) $row['target']) === '') {
                    continue;
                }

                $target = Percent::basisPoints($row['target']);

                if ($target === null || $target < 1 || $target > 10000) {
                    throw new GovernanceRefused("The target for {$metric->label()} must be between 0.01% and 100%.");
                }

                $credit = blank($row['credit'] ?? null) ? 0 : Percent::basisPoints($row['credit']);
                $cap = blank($row['cap'] ?? null) ? 0 : Percent::basisPoints($row['cap']);

                if ($credit === null || $cap === null || $credit > 10000 || $cap > 10000) {
                    throw new GovernanceRefused("The credit and the cap for {$metric->label()} must be percentages between 0% and 100%, such as 2 or 2.5.");
                }

                $rows[] = ['metric' => $metric, 'target_basis_points' => $target, 'credit_basis_points' => $credit, 'credit_cap_basis_points' => $cap];
            }

            ContractServiceLevel::query()->where('sla_contract_id', $locked->getKey())->delete();

            foreach ($rows as $row) {
                ContractServiceLevel::query()->create($row + ['sla_contract_id' => $locked->getKey()]);
            }

            $this->audit->record('contract.levels_set', ['subject' => $locked, 'actor' => $actor, 'after' => ['reference' => $locked->reference, 'levels' => count($rows)]]);
        });
    }

    /** @throws GovernanceRefused */
    public function activate(SlaContract $contract, User $actor): SlaContract
    {
        return $this->move($contract, $actor, ContractStatus::Active, [ContractStatus::Draft], 'contract.activated');
    }

    /** @throws GovernanceRefused */
    public function terminate(SlaContract $contract, User $actor, string $reason): SlaContract
    {
        if (trim($reason) === '') {
            throw new GovernanceRefused('Say why the contract is ending.');
        }

        return $this->move($contract, $actor, ContractStatus::Terminated, [ContractStatus::Draft, ContractStatus::Active], 'contract.terminated', trim($reason));
    }

    /** Contracts whose end date has passed become expired, once, and the change is recorded. Returns how many. */
    public function expireOverdue(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $count = 0;

        foreach (SlaContract::query()->where('status', ContractStatus::Active->value)->where('ends_on', '<', $today->toDateString())->get() as $contract) {
            $contract->forceFill(['status' => ContractStatus::Expired])->save();
            $this->audit->record('contract.expired', ['subject' => $contract, 'after' => ['reference' => $contract->reference, 'ended' => $contract->ends_on->toDateString()], 'source' => 'system']);
            $count++;
        }

        return $count;
    }

    /**
     * Active contracts inside their renewal notice period, soonest first.
     *
     * @return Collection<int, array{contract: SlaContract, days_left: int}>
     */
    public function renewalsDue(?CarbonImmutable $today = null): Collection
    {
        $today ??= CarbonImmutable::today();

        return SlaContract::query()->where('status', ContractStatus::Active->value)->where('ends_on', '>=', $today->toDateString())->orderBy('ends_on')->limit(200)->get()
            ->map(fn (SlaContract $c) => ['contract' => $c, 'days_left' => (int) $today->diffInDays($c->ends_on->toImmutable(), false)])
            ->filter(fn (array $row) => $row['days_left'] <= $row['contract']->renewal_notice_days)->values();
    }

    /**
     * What a contract owes for a period, from the attainment figures of the quarterly review. A missed target is counted in whole percentage points; the credit
     * is that many points times the contract's credit rate, never more than its cap, as a share of one month's fee. A measure with no data owes nothing.
     *
     * @param  array<string, float|int|null>  $attained  percent attained by metric value (response, resolution, availability)
     * @return list<array{metric: string, label: string, target: float, attained: float|null, missed_points: int, credit_percent: float, credit_cents: int, note: string}>
     */
    public function credits(SlaContract $contract, array $attained): array
    {
        $lines = [];

        foreach ($contract->levels()->get() as $level) {
            $actual = $attained[$level->metric->value] ?? null;
            $target = $level->target_basis_points / 100;

            if ($actual === null) {
                $lines[] = ['metric' => $level->metric->value, 'label' => $level->metric->label(), 'target' => $target, 'attained' => null, 'missed_points' => 0, 'credit_percent' => 0.0, 'credit_cents' => 0, 'note' => 'No figure for this measure yet, so no credit is worked out.'];

                continue;
            }

            $missed = max(0, (int) ceil($target - (float) $actual));
            $basis = min($level->credit_cap_basis_points > 0 ? $level->credit_cap_basis_points : PHP_INT_MAX, $missed * $level->credit_basis_points);
            $lines[] = [
                'metric' => $level->metric->value, 'label' => $level->metric->label(), 'target' => $target, 'attained' => (float) $actual, 'missed_points' => $missed, 'credit_percent' => $basis / 100,
                'credit_cents' => intdiv($contract->monthly_fee_cents * $basis, 10000), 'note' => $missed === 0 ? 'Target met.' : "Missed by {$missed} point".($missed === 1 ? '' : 's').'.',
            ];
        }

        return $lines;
    }

    /**
     * @param  list<ContractStatus>  $from
     *
     * @throws GovernanceRefused
     */
    private function move(SlaContract $contract, User $actor, ContractStatus $next, array $from, string $action, ?string $reason = null): SlaContract
    {
        return DB::transaction(function () use ($contract, $actor, $next, $from, $action, $reason): SlaContract {
            $locked = SlaContract::query()->lockForUpdate()->findOrFail($contract->getKey());

            if (! in_array($locked->status, $from, true)) {
                throw new GovernanceRefused('A contract that is '.strtolower($locked->status->label()).' cannot become '.strtolower($next->label()).'.');
            }

            $before = $locked->status;
            $locked->forceFill(['status' => $next])->save();
            $this->audit->record($action, ['subject' => $locked, 'actor' => $actor, 'reason' => $reason, 'before' => ['status' => $before->value], 'after' => ['reference' => $locked->reference, 'status' => $next->value]]);

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws GovernanceRefused
     */
    private function fields(array $data): array
    {
        $vendor = trim((string) ($data['vendor'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));

        if ($vendor === '' || $title === '') {
            throw new GovernanceRefused('A contract needs the supplier and a title.');
        }

        try {
            $start = CarbonImmutable::parse((string) ($data['starts_on'] ?? ''));
            $end = CarbonImmutable::parse((string) ($data['ends_on'] ?? ''));
        } catch (\Throwable) {
            throw new GovernanceRefused('Give the date the contract starts and the date it ends.');
        }

        if ($end->lessThanOrEqualTo($start)) {
            throw new GovernanceRefused('The contract must end after it starts.');
        }

        $rawFee = $data['monthly_fee'] ?? null;
        $feeCents = blank($rawFee) ? 0 : Cents::parse($rawFee);

        if ($feeCents === null) {
            throw new GovernanceRefused('The monthly fee is not an amount. Use digits such as 12500 or 12 500.50, with no minus sign.');
        }

        return [
            'vendor' => $vendor, 'title' => $title, 'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
            'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString(), 'renewal_notice_days' => min(365, max(0, (int) ($data['renewal_notice_days'] ?? 90))),
            'monthly_fee_cents' => $feeCents, 'sla_policy_id' => ! empty($data['sla_policy_id']) ? (int) $data['sla_policy_id'] : null,
        ];
    }
}
