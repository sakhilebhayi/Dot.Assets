<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\SupportEventKind;
use App\Enums\SupportStatus;
use App\Models\SupportCall;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The scheduled half of the service levels (spec section 21): it stamps, once, the moment a call passes its warning or its target, tells the right people, and closes
 * resolved calls nobody answered. It reads the stored instants (indexed), so it only ever looks at open calls, and each stamp is a compare-and-set, so two runs at
 * the same time cannot raise the same warning twice. The monitoring page does not depend on it: that reads the clock itself.
 *
 * Run for ONE organisation at a time (the command names it).
 */
class SupportEvaluator
{
    public function __construct(private readonly SupportLines $lines, private readonly SupportNotices $notices, private readonly SupportCalls $calls) {}

    /** @return array{warnings: int, breaches: int, closed: int} */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $open = array_map(fn (SupportStatus $s) => $s->value, array_filter(SupportStatus::cases(), fn (SupportStatus $s) => $s->isOpen()));
        $counts = ['warnings' => 0, 'breaches' => 0, 'closed' => 0];

        // The response clock stops when the desk first answers; the resolution clock stops while the call waits.
        $this->clock($counts, SupportCall::query()->whereIn('status', $open)->whereNull('responded_at'), 'response', $now);
        $this->clock($counts, SupportCall::query()->whereIn('status', $open)->whereNull('sla_paused_at'), 'resolution', $now);

        $days = max(1, (int) config('assets.support.auto_close_days', 5));
        SupportCall::query()->where('status', SupportStatus::Resolved->value)->where('resolved_at', '<=', $now->subDays($days))->orderBy('id')->chunkById(100, function ($calls) use (&$counts): void {
            foreach ($calls as $call) {
                try {
                    $this->calls->autoClose($call);
                    $counts['closed']++;
                } catch (SupportRefused) {
                    // It changed since it was read (reopened, say): leave it.
                }
            }
        });

        return $counts;
    }

    /**
     * @param  array{warnings: int, breaches: int, closed: int}  $counts
     * @param  Builder<SupportCall>  $query
     */
    private function clock(array &$counts, Builder $query, string $which, CarbonImmutable $now): void
    {
        foreach (['warn' => 'warnings', 'due' => 'breaches'] as $kind => $counter) {
            $at = "{$which}_{$kind}_at";
            $stamp = $which.($kind === 'warn' ? '_warned_at' : '_breached_at');

            // A call already past its target gets the breach only, not a warning for the same clock as well.
            $filtered = (clone $query)->whereNotNull($at)->where($at, '<=', $now)->whereNull($stamp);
            $filtered = $kind === 'warn' ? $filtered->where("{$which}_due_at", '>', $now) : $filtered;

            $filtered->orderBy('id')->chunkById(100, function ($calls) use ($which, $kind, $stamp, $now, &$counts, $counter): void {
                foreach ($calls as $call) {
                    $claimed = SupportCall::query()->whereKey($call->getKey())->whereNull($stamp)->update([$stamp => $now]);

                    if ($claimed !== 1) {
                        continue;
                    }

                    $counts[$counter]++;
                    $this->raise($call, $which, $kind === 'warn', $now);
                }
            });
        }
    }

    private function raise(SupportCall $call, string $which, bool $warning, CarbonImmutable $now): void
    {
        $what = $which === 'response' ? 'its response target' : 'its resolution target';
        $title = $warning ? 'A call is close to its target' : 'A call missed its target';
        $message = $warning ? "{$call->reference} is approaching {$what}." : "{$call->reference} has passed {$what}.";

        DB::transaction(fn () => $this->calls->event($call, $warning ? SupportEventKind::SlaWarning : SupportEventKind::SlaBreach, null, $message, 'internal', ['clock' => $which]));

        $people = $call->assigned_to !== null ? User::query()->whereKey($call->assigned_to)->get() : $this->lines->staffOf($call->line);

        if (! $warning) {
            $people = $people->merge($this->lines->staffOf(1))->unique('id');
        }

        $this->notices->call($people, $warning ? 'support.sla_warning' : 'support.sla_breach', $title, $call, $message);
    }
}
