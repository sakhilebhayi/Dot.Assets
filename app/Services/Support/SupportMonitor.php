<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\SupportPriority;
use App\Enums\SupportStatus;
use App\Models\SlaPolicy;
use App\Models\SupportCall;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The numbers behind the monitoring page (spec section 21), all computed from the stored instants and the clock: what is open, what is close to or past its target,
 * what is waiting in which line, and how often the targets were met over a period, against the share each service level promises. Every figure is a count of real calls.
 */
class SupportMonitor
{
    /**
     * @return array<string, mixed>
     */
    public function summary(int $days = 30, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $open = array_map(fn (SupportStatus $s) => $s->value, array_filter(SupportStatus::cases(), fn (SupportStatus $s) => $s->isOpen()));
        $base = fn (): Builder => SupportCall::query()->whereIn('status', $open);

        $response = fn (): Builder => $base()->whereNull('responded_at')->whereNotNull('response_due_at');
        $resolution = fn (): Builder => $base()->whereNull('sla_paused_at')->whereNotNull('resolution_due_at');

        return [
            'open' => $base()->count(),
            'unassigned' => $base()->whereNull('assigned_to')->count(),
            'escalated' => $base()->where('status', SupportStatus::Escalated->value)->count(),
            'waiting' => $base()->whereNotNull('sla_paused_at')->count(),
            'by_line' => $base()->selectRaw('line, count(*) as n')->groupBy('line')->orderBy('line')->pluck('n', 'line')->all(),
            'by_priority' => $base()->selectRaw('priority, count(*) as n')->groupBy('priority')->pluck('n', 'priority')->all(),
            'response' => $this->buckets($response, 'response', $now),
            'resolution' => $this->buckets($resolution, 'resolution', $now),
            'compliance' => $this->compliance($days, $now),
            'days' => $days,
            'worst' => $base()->whereNull('sla_paused_at')->whereNotNull('resolution_due_at')->where('resolution_due_at', '<', $now)->with(['assignee:id,name'])->orderBy('resolution_due_at')->limit(10)->get(),
        ];
    }

    /**
     * @param  callable(): Builder<SupportCall>  $query
     * @return array{ok: int, warning: int, breached: int}
     */
    private function buckets(callable $query, string $which, CarbonImmutable $now): array
    {
        $due = "{$which}_due_at";
        $warn = "{$which}_warn_at";
        $breached = $query()->where($due, '<', $now)->count();
        $warning = $query()->where($due, '>=', $now)->where($warn, '<=', $now)->count();

        return ['ok' => max(0, $query()->count() - $breached - $warning), 'warning' => $warning, 'breached' => $breached];
    }

    /**
     * Calls resolved inside the period: how many met each target, in total and by priority, with the share the service level promises.
     *
     * @return array{total: int, response_met: int, resolution_met: int, response_percent: int|null, resolution_percent: int|null, target: int|null, by_priority: array<string, array{total: int, resolution_met: int}>, policies: list<array{name: string, target: int}>}
     */
    private function compliance(int $days, CarbonImmutable $now): array
    {
        $period = fn (): Builder => SupportCall::query()->whereNotNull('resolved_at')->where('resolved_at', '>=', $now->subDays($days))->whereNotNull('resolution_due_at');
        $total = $period()->count();
        $responseMet = $period()->whereNotNull('responded_at')->whereColumn('responded_at', '<=', 'response_due_at')->count();
        $resolutionMet = $period()->whereColumn('resolved_at', '<=', 'resolution_due_at')->count();
        $policies = SlaPolicy::query()->orderBy('id')->get(['name', 'achievement_percent'])->map(fn (SlaPolicy $p) => ['name' => $p->name, 'target' => $p->achievement_percent])->all();

        $byPriority = [];

        foreach (SupportPriority::cases() as $priority) {
            $n = $period()->where('priority', $priority->value)->count();
            $byPriority[$priority->value] = ['total' => $n, 'resolution_met' => $n === 0 ? 0 : $period()->where('priority', $priority->value)->whereColumn('resolved_at', '<=', 'resolution_due_at')->count()];
        }

        return [
            'total' => $total, 'response_met' => $responseMet, 'resolution_met' => $resolutionMet,
            'response_percent' => $total === 0 ? null : (int) round(100 * $responseMet / $total), 'resolution_percent' => $total === 0 ? null : (int) round(100 * $resolutionMet / $total),
            'target' => SlaPolicy::query()->where('is_default', true)->value('achievement_percent'), 'by_priority' => $byPriority, 'policies' => $policies,
        ];
    }
}
