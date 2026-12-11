<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ApprovalStatus;
use App\Enums\SupportStatus;
use App\Models\ApprovalRequest;
use App\Models\SupportCall;
use App\Models\Team;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each organisation linked to it, what in its Dot.Assets register waits for someone, and the figures
 * for its Dot.Assets card. Three things, each read inside the organisation's own scope:
 *
 *   work orders still open that are overdue or due within a week (the maintenance page's own rule for overdue: due before today),
 *   support calls past their response or resolution time, or past the warning point before it (clock not paused),
 *   asset changes waiting for approval.
 *
 * A work order or support call goes to the person it is assigned to when they signed in through InfoDot; anything else goes to the company's
 * owners and admins. Each report is the organisation's whole current set ("complete"), so anything finished drops out on the next run.
 * Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'assets:report-activity';

    protected $description = 'Send each linked organisation\'s due maintenance, late support calls and waiting approvals to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    /** Work orders due this many days ahead are reported as due soon. */
    private const AHEAD_DAYS = 7;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    [$items, $summary] = CurrentOrganisation::run($team->id, fn () => [$this->items(), $this->summary()]);

                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $items,
                        'complete' => true,
                        'summary' => $summary,
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Assets on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The organisation's figures for its Dot.Assets card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(): array
    {
        $today = CarbonImmutable::today();
        $overdue = $this->openWorkOrders()->whereDate('due_on', '<', $today->toDateString())->count();
        $dueThisWeek = $this->openWorkOrders()->whereDate('due_on', '>=', $today->toDateString())
            ->whereDate('due_on', '<=', $today->addDays(self::AHEAD_DAYS)->toDateString())->count();
        $late = $this->lateCalls(CarbonImmutable::now())->count();
        $approvals = ApprovalRequest::query()->where('status', ApprovalStatus::Pending->value)->count();

        return [
            ['label' => 'Work orders overdue', 'count' => $overdue, 'tone' => $overdue > 0 ? 'attention' : 'normal', 'url' => route('maintenance.index')],
            ['label' => 'Support calls past their time', 'count' => $late, 'tone' => $late > 0 ? 'attention' : 'normal', 'url' => route('support.index')],
            ['label' => 'Approvals waiting', 'count' => $approvals, 'tone' => $approvals > 0 ? 'warning' : 'normal', 'url' => route('approvals.index')],
            ['label' => 'Maintenance due this week', 'count' => $dueThisWeek, 'tone' => 'normal', 'url' => route('maintenance.index')],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(): array
    {
        $now = CarbonImmutable::now();
        $today = CarbonImmutable::today();
        $people = User::query()->whereNotNull('infodot_user_uuid')->pluck('infodot_user_uuid', 'id');

        $orders = $this->openWorkOrders()->whereDate('due_on', '<=', $today->addDays(self::AHEAD_DAYS)->toDateString())
            ->with('asset')->orderBy('due_on')->orderBy('id')->limit(self::LIMIT)->get()
            ->map(function (WorkOrder $order) use ($today, $people) {
                $due = CarbonImmutable::instance($order->due_on)->startOfDay();
                [$kind, $what, $priority] = match (true) {
                    $due->lt($today) => ['overdue', 'Was due '.$due->format('j M'), 'high'],
                    $due->eq($today) => ['due_today', 'Due today', 'high'],
                    default => ['due_soon', 'Due '.$due->format('j M'), 'normal'],
                };
                $asset = $order->asset !== null ? ' ('.$order->asset->asset_number.')' : '';

                return $this->item('work-'.$order->id, $order->reference.': '.$order->title.$asset, $what, $kind, $priority,
                    route('maintenance.show', $order->id), $due->lte($today) ? $today : $due->subDay(), $people->get((int) $order->assigned_to), $due);
            });

        $calls = $this->lateCalls($now)->orderBy('id')->limit(self::LIMIT)->get()
            ->map(function (SupportCall $call) use ($now, $people) {
                $answered = $call->responded_at !== null;
                $due = CarbonImmutable::instance(($answered ? $call->resolution_due_at : $call->response_due_at) ?? $now);
                $late = $due->lt($now);
                $what = ($answered ? 'To be resolved by ' : 'To be answered by ').$due->format('j M H:i').($late ? ', now late' : '');
                [$kind, $priority] = $late ? ['overdue', 'high'] : [$due->isSameDay($now) ? 'due_today' : 'due_soon', 'high'];

                return $this->item('call-'.$call->id, 'Support call '.$call->reference.': '.$call->title, $what, $kind, $priority,
                    route('support.show', $call->id), $now, $people->get((int) $call->assigned_to), $due);
            });

        $approvals = ApprovalRequest::query()->where('status', ApprovalStatus::Pending->value)->with('asset')->orderBy('id')->limit(self::LIMIT)->get()
            ->map(function (ApprovalRequest $request) {
                $asset = $request->asset !== null ? ': '.$request->asset->asset_number : '';
                $since = CarbonImmutable::instance($request->created_at ?? CarbonImmutable::now());

                return $this->item('approval-'.$request->id, 'Approve '.mb_strtolower($request->kind->label()).$asset, 'Waiting since '.$since->format('j M'),
                    'approval', 'high', route('approvals.index'), $since, null, null);
            });

        return collect()->concat($orders)->concat($calls)->concat($approvals)
            ->sortBy([['priority', 'asc'], ['at', 'asc']])->take(self::LIMIT)
            ->map(fn (array $item) => array_filter($item, fn ($v) => $v !== null))->values()->all();
    }

    /** @return Builder<WorkOrder> */
    private function openWorkOrders(): Builder
    {
        return WorkOrder::query()->whereIn('status', [WorkOrder::OPEN, WorkOrder::IN_PROGRESS]);
    }

    /**
     * Open calls whose clock runs and whose next deadline (the answer, or once answered the fix) has passed its warning point.
     *
     * @return Builder<SupportCall>
     */
    private function lateCalls(CarbonImmutable $now): Builder
    {
        $closed = array_map(fn (SupportStatus $s) => $s->value, array_filter(SupportStatus::cases(), fn (SupportStatus $s) => ! $s->isOpen()));

        return SupportCall::query()->whereNotIn('status', $closed)->whereNull('sla_paused_at')
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $r) => $r->whereNull('responded_at')->where(fn (Builder $t) => $t->where('response_warn_at', '<=', $now)->orWhere('response_due_at', '<=', $now)))
                ->orWhere(fn (Builder $r) => $r->where(fn (Builder $t) => $t->where('resolution_warn_at', '<=', $now)->orWhere('resolution_due_at', '<=', $now))));
    }

    /**
     * @param  mixed  $person  the InfoDot id of the person it is assigned to, if any
     * @return array<string, string|null>
     */
    private function item(string $id, string $title, string $what, string $kind, string $priority, string $url, CarbonImmutable $at, mixed $person, ?CarbonImmutable $due): array
    {
        $person = is_string($person) && $person !== '' ? $person : null;

        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'due' => $due?->toDateString(),
            'url' => $url,
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => $person !== null ? 'person' : 'approvers',
            'person' => $person,
        ];
    }
}
