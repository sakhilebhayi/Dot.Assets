<?php

declare(strict_types=1);

namespace App\Services\Maintenance;

use App\Enums\Permission;
use App\Models\Asset;
use App\Models\MaintenancePlan;
use App\Models\SupportCall;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Support\SupportNotices;
use App\Services\Support\SupportNumbers;
use App\Support\BusinessTurn;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Preventive maintenance (spec section 33). A plan says "do this to this asset, or to every asset of this category, every N days". The schedule is FIXED: a plan's next
 * due date moves on by its interval when its work orders are made, not when they are finished, so a late job does not push the next one back. If the scheduler was
 * paused for several cycles, one work order is made for the oldest missed date, not one per missed cycle. Work orders can also be raised by hand, linked to the support
 * call that asked for them. Every change is in the audit trail; a person is told in the app when a work order is assigned to them.
 */
class Maintenance
{
    public function __construct(private readonly SupportNumbers $numbers, private readonly AuditLog $audit, private readonly SupportNotices $notices, private readonly AccessResolver $access) {}

    /** @param  array{name: string, asset_id?: int|null, asset_category_id?: int|null, interval_days: int, next_due_on?: string|null, notes?: string|null}  $data */
    public function createPlan(User $by, array $data): MaintenancePlan
    {
        $assetId = $data['asset_id'] ?? null;
        $categoryId = $data['asset_category_id'] ?? null;

        if (($assetId === null) === ($categoryId === null)) {
            throw new MaintenanceRefused('Choose one asset or one category, not both and not neither.');
        }

        $interval = (int) $data['interval_days'];

        if ($interval < 1 || $interval > 3650) {
            throw new MaintenanceRefused('The interval must be between 1 day and 10 years.');
        }

        if ($assetId !== null && ! Asset::query()->whereKey($assetId)->exists()) {
            throw new MaintenanceRefused('That asset is not in this organisation.');
        }

        // A role narrowed to a department plans only for assets it covers, and a plan for a whole category is company-wide (round 3 review F1).
        $asset = $assetId === null ? null : Asset::query()->find($assetId);

        if (! $this->access->coversAsset($by, Permission::MaintenanceManage, $asset)) {
            throw new MaintenanceRefused($asset === null ? 'A plan for a whole category needs a role that covers the whole company.' : 'That asset is outside what your role covers.');
        }

        $due = ! blank($data['next_due_on'] ?? null) ? CarbonImmutable::parse((string) $data['next_due_on'])->startOfDay() : CarbonImmutable::today()->addDays($interval);

        return DB::transaction(function () use ($by, $data, $assetId, $categoryId, $interval, $due): MaintenancePlan {
            $plan = MaintenancePlan::query()->create([
                'name' => mb_substr(trim($data['name']), 0, 160), 'asset_id' => $assetId, 'asset_category_id' => $categoryId, 'interval_days' => $interval,
                'next_due_on' => $due->toDateString(), 'active' => true, 'notes' => $data['notes'] ?? null, 'created_by' => $by->getKey(),
            ]);
            $this->audit->record('maintenance.plan_created', ['actor' => $by, 'subject' => $plan, 'after' => ['name' => $plan->name, 'interval_days' => $interval, 'next_due_on' => $due->toDateString()]]);

            return $plan;
        });
    }

    public function setActive(User $by, MaintenancePlan $plan, bool $active): void
    {
        BusinessTurn::fresh($plan, function () use ($by, $plan, $active): void {
            if ($plan->active === $active) {
                return;
            }

            $plan->forceFill(['active' => $active])->save();
            $this->audit->record($active ? 'maintenance.plan_resumed' : 'maintenance.plan_paused', ['actor' => $by, 'subject' => $plan]);
        });
    }

    /** @param  array{asset_id: int, title: string, due_on: string, support_call_id?: int|null, assigned_to?: int|null, notes?: string|null}  $data */
    public function raise(User $by, array $data, ?MaintenancePlan $plan = null): WorkOrder
    {
        $asset = Asset::query()->find($data['asset_id']);

        if ($asset === null) {
            throw new MaintenanceRefused('That asset is not in this organisation.');
        }

        // Work raised by hand must be about an asset the person's role covers; the schedule raises work from a plan that was already checked.
        if ($plan === null && ! $this->access->coversAsset($by, Permission::MaintenanceManage, $asset)) {
            throw new MaintenanceRefused('That asset is outside what your role covers.');
        }

        $callId = $data['support_call_id'] ?? null;
        $call = $callId === null ? null : SupportCall::query()->find($callId);

        if ($callId !== null && ($call === null || ($plan === null && ! Gate::forUser($by)->allows('view', $call)))) {
            throw new MaintenanceRefused('That support call is not in this organisation.');
        }

        $assignee = ! empty($data['assigned_to']) ? User::query()->find($data['assigned_to']) : null;

        if ($assignee !== null && ! $this->access->can($assignee, Permission::MaintenanceWork)) {
            throw new MaintenanceRefused('That person cannot carry out maintenance work.');
        }

        $order = DB::transaction(function () use ($by, $data, $plan, $callId, $assignee): WorkOrder {
            $order = WorkOrder::query()->create([
                'reference' => $this->numbers->next(SupportNumbers::WORK_ORDER), 'maintenance_plan_id' => $plan?->getKey(), 'asset_id' => $data['asset_id'], 'support_call_id' => $callId,
                'title' => mb_substr(trim($data['title']), 0, 160), 'status' => WorkOrder::OPEN, 'due_on' => CarbonImmutable::parse($data['due_on'])->toDateString(),
                'notes' => $data['notes'] ?? null, 'created_by' => $by->getKey(), 'assigned_to' => $assignee?->getKey(),
            ]);
            $this->audit->record('maintenance.work_order_raised', ['actor' => $by, 'subject' => $order, 'after' => ['reference' => $order->reference, 'asset_id' => $order->asset_id, 'due_on' => $order->due_on->toDateString()]]);

            return $order;
        });

        if ($assignee !== null) {
            $this->notices->to([$assignee], 'maintenance.assigned', "Work order {$order->reference} is yours", $order->title, route('maintenance.show', $order), $by->getKey());
        }

        return $order;
    }

    public function assign(User $by, WorkOrder $order, ?User $to): void
    {
        BusinessTurn::fresh($order, function () use ($by, $order, $to): void {
            $this->mustBeOpen($order);

            if ($to !== null && ! $this->access->can($to, Permission::MaintenanceWork)) {
                throw new MaintenanceRefused('That person cannot carry out maintenance work.');
            }

            $before = $order->assigned_to;
            $order->forceFill(['assigned_to' => $to?->getKey()])->save();
            $this->audit->record('maintenance.work_order_assigned', ['actor' => $by, 'subject' => $order, 'before' => ['assigned_to' => $before], 'after' => ['assigned_to' => $to?->getKey()]]);

            if ($to !== null) {
                $this->notices->to([$to], 'maintenance.assigned', "Work order {$order->reference} is yours", $order->title, route('maintenance.show', $order), $by->getKey());
            }
        });
    }

    public function start(User $by, WorkOrder $order): void
    {
        BusinessTurn::fresh($order, function () use ($by, $order): void {
            if ($order->status !== WorkOrder::OPEN) {
                throw new MaintenanceRefused('Only an open work order can be started.');
            }

            $order->forceFill(['status' => WorkOrder::IN_PROGRESS, 'started_at' => now(), 'assigned_to' => $order->assigned_to ?? $by->getKey()])->save();
            $this->audit->record('maintenance.work_order_started', ['actor' => $by, 'subject' => $order]);
        });
    }

    public function complete(User $by, WorkOrder $order, ?int $costCents, ?string $notes, ?string $completedOn = null): void
    {
        BusinessTurn::fresh($order, function () use ($by, $order, $costCents, $notes, $completedOn): void {
            $this->mustBeOpen($order);
            $day = $completedOn !== null && $completedOn !== '' ? CarbonImmutable::parse($completedOn)->startOfDay() : CarbonImmutable::today();

            if ($day->isFuture()) {
                throw new MaintenanceRefused('The work cannot have been finished in the future.');
            }

            $order->forceFill([
                'status' => WorkOrder::DONE, 'completed_on' => $day->toDateString(), 'cost_cents' => $costCents, 'completed_by' => $by->getKey(),
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : $order->notes,
            ])->save();

            if ($order->maintenance_plan_id !== null) {
                MaintenancePlan::query()->whereKey($order->maintenance_plan_id)->update(['last_done_on' => $day->toDateString()]);
            }

            $this->audit->record('maintenance.work_order_completed', ['actor' => $by, 'subject' => $order, 'after' => ['completed_on' => $day->toDateString(), 'cost_cents' => $costCents]]);
        });
    }

    public function cancel(User $by, WorkOrder $order, string $reason): void
    {
        BusinessTurn::fresh($order, function () use ($by, $order, $reason): void {
            $this->mustBeOpen($order);

            if (trim($reason) === '') {
                throw new MaintenanceRefused('Say why the work order is cancelled.');
            }

            $order->forceFill(['status' => WorkOrder::CANCELLED])->save();
            $this->audit->record('maintenance.work_order_cancelled', ['actor' => $by, 'subject' => $order, 'reason' => $reason]);
        });
    }

    /**
     * Make the work orders for every active plan of the current organisation that has fallen due. Returns how many were made. An asset that is archived, or that already has
     * an open work order from the same plan, is skipped; the plan still moves on, so the next cycle is not delayed.
     */
    public function generateDue(?CarbonImmutable $today = null, ?User $by = null): int
    {
        $today ??= CarbonImmutable::today();
        $made = 0;

        MaintenancePlan::query()->where('active', true)->whereDate('next_due_on', '<=', $today->toDateString())->orderBy('id')->each(function (MaintenancePlan $plan) use ($today, &$made, $by): void {
            // Work made by the schedule is attributed to the person who made the plan, so the audit trail names a real, accountable person.
            $actor = $by ?? User::query()->findOrFail($plan->created_by);
            $made += BusinessTurn::fresh($plan, function () use ($plan, $today, $actor): int {
                if (! $plan->active || $plan->next_due_on->toDateString() > $today->toDateString()) {
                    return 0;
                }

                $due = CarbonImmutable::parse($plan->next_due_on->toDateString());
                $next = $due;

                while ($next->lessThanOrEqualTo($today)) {
                    $next = $next->addDays($plan->interval_days);
                }

                $plan->forceFill(['next_due_on' => $next->toDateString()])->save();
                $count = 0;

                foreach ($this->assetsOf($plan) as $asset) {
                    $open = WorkOrder::query()->where('maintenance_plan_id', $plan->getKey())->where('asset_id', $asset->getKey())->whereIn('status', [WorkOrder::OPEN, WorkOrder::IN_PROGRESS])->exists();

                    if ($open) {
                        continue;
                    }

                    $this->raiseFromPlan($plan, $asset, $due, $actor);
                    $count++;
                }

                return $count;
            });
        });

        return $made;
    }

    /** The open work orders that should have been done by now. */
    public function overdueCount(?CarbonImmutable $today = null, ?User $for = null): int
    {
        $query = WorkOrder::query();

        if ($for !== null) {
            $this->access->limitByAssetColumn($query, $for, Permission::MaintenanceView);
        }

        return $query->whereIn('status', [WorkOrder::OPEN, WorkOrder::IN_PROGRESS])->whereDate('due_on', '<', ($today ?? CarbonImmutable::today())->toDateString())->count();
    }

    /** @return iterable<Asset> */
    private function assetsOf(MaintenancePlan $plan): iterable
    {
        if ($plan->asset_id !== null) {
            return Asset::query()->whereKey($plan->asset_id)->whereNull('archived_at')->get();
        }

        return Asset::query()->where('category_id', $plan->asset_category_id)->whereNull('archived_at')->orderBy('id')->limit(2000)->get();
    }

    private function raiseFromPlan(MaintenancePlan $plan, Asset $asset, CarbonImmutable $due, User $actor): WorkOrder
    {
        $order = WorkOrder::query()->create([
            'reference' => $this->numbers->next(SupportNumbers::WORK_ORDER), 'maintenance_plan_id' => $plan->getKey(), 'asset_id' => $asset->getKey(),
            'title' => mb_substr($plan->name.': '.$asset->description, 0, 160), 'status' => WorkOrder::OPEN, 'due_on' => $due->toDateString(), 'created_by' => $actor->getKey(),
        ]);
        $this->audit->record('maintenance.work_order_raised', ['actor' => $actor, 'subject' => $order, 'source' => 'plan', 'after' => ['reference' => $order->reference, 'plan' => $plan->name, 'due_on' => $due->toDateString()]]);

        return $order;
    }

    private function mustBeOpen(WorkOrder $order): void
    {
        if (! $order->isOpen()) {
            throw new MaintenanceRefused('This work order is already finished or cancelled.');
        }
    }
}
