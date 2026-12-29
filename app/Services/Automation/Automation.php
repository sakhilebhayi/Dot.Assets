<?php

declare(strict_types=1);

namespace App\Services\Automation;

use App\Enums\Permission;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Team;
use App\Models\User;
use App\Notifications\SupportNotice;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Notifications\NoticeEvents;
use App\Support\BusinessTurn;
use App\Support\CurrentOrganisation;
use App\Support\OperatorAlert;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * The automation engine (spec section 44). The rules are a fixed catalogue (AutomationCatalogue); a rule is only a switch, a threshold and one number. This class runs
 * them, and the guards that keep a repetitive job from becoming a problem are here:
 *
 *  - ONE VOICE PER PERIOD. A real run claims its day, week, month or quarter before it asks anything (a unique row), so two runs at once, a retry or a second server can
 *    never send the same notice twice.
 *  - NO LOOPS. Rules run only from the schedule or a person's dry run; nothing a rule does (a notice, a draft review) can start a rule, and a run started while another
 *    is running is refused.
 *  - A CAP. At most 200 people are told by one run.
 *  - A BREAKER. A rule that fails three runs in a row switches itself off and raises an operator alert, instead of failing every hour for ever.
 *  - A DRY RUN asks the same question and shows the answer, but claims nothing, tells nobody and makes nothing.
 *
 * Automation never approves, signs off or edits register data. Every switch, change and run is an audit entry.
 */
class Automation
{
    public const MAX_TOLD = 200;

    public const BREAKER = 3;

    private static bool $running = false;

    public function __construct(private readonly AutomationCatalogue $catalogue, private readonly AuditLog $audit, private readonly AccessResolver $access) {}

    /** Make the rules that do not exist yet (all off). @return int how many were made */
    public function install(User $actor): int
    {
        return DB::transaction(function () use ($actor): int {
            $made = 0;

            foreach (AutomationCatalogue::CHECKS as $key => $check) {
                $rule = AutomationRule::query()->firstOrCreate(['check_key' => $key], ['active' => false, 'threshold' => $check['threshold'], 'param' => $check['param']['default'] ?? null]);
                $made += $rule->wasRecentlyCreated ? 1 : 0;
            }

            if ($made > 0) {
                $this->audit->record('automation.installed', ['subject_type' => 'automation', 'subject_id' => null, 'actor' => $actor, 'after' => ['rules' => $made]]);
            }

            return $made;
        });
    }

    /** @throws AutomationRefused */
    public function update(User $actor, AutomationRule $rule, bool $active, int $threshold, ?int $param): AutomationRule
    {
        $check = AutomationCatalogue::CHECKS[$rule->check_key] ?? throw new AutomationRefused('That check does not exist.');

        if ($threshold < 0 || $threshold > 10000) {
            throw new AutomationRefused('The threshold must be between 0 and 10 000.');
        }

        if ($check['param'] !== null) {
            $param ??= $check['param']['default'];

            if ($param < $check['param']['min'] || $param > $check['param']['max']) {
                throw new AutomationRefused($check['param']['label'].' must be between '.$check['param']['min'].' and '.$check['param']['max'].'.');
            }
        } else {
            $param = null;
        }

        if ($active && ! empty($check['makes_draft']) && ! $this->access->can($actor, Permission::ReviewsGenerate)) {
            throw new AutomationRefused('This rule makes a draft review in your name, so only someone who may generate reviews can switch it on.');
        }

        return BusinessTurn::fresh($rule, function () use ($actor, $rule, $active, $threshold, $param): AutomationRule {
            $before = $rule->only(['active', 'threshold', 'param']);
            $rule->forceFill(['active' => $active, 'threshold' => $threshold, 'param' => $param, 'failures' => $active ? ($rule->active ? $rule->failures : 0) : $rule->failures, 'enabled_by' => $active && ! $rule->active ? $actor->getKey() : $rule->enabled_by])->save();
            $this->audit->record('automation.rule_updated', ['subject_type' => 'automation_rule', 'subject_id' => (int) $rule->getKey(), 'actor' => $actor, 'before' => $before, 'after' => ['check' => $rule->check_key] + $rule->only(['active', 'threshold', 'param'])]);

            return $rule;
        });
    }

    /** A dry run: what the rule would find and say, now. Nothing is claimed, sent or made. */
    public function dryRun(User $actor, AutomationRule $rule, ?CarbonImmutable $now = null): AutomationRun
    {
        return $this->run($rule, $now ?? CarbonImmutable::now(), true, $actor) ?? throw new AutomationRefused('Another run is going on. Try again in a moment.');
    }

    /**
     * Run every active rule, in every organisation, whose period has not been spoken for yet. Returns how many rules ran.
     */
    public function runDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $ran = 0;

        foreach (DB::table('automation_rules')->where('active', true)->distinct()->pluck('organisation_id') as $organisation) {
            if (! Team::query()->whereKey($organisation)->exists()) {
                continue;
            }

            CurrentOrganisation::run((int) $organisation, function () use ($now, &$ran): void {
                $lock = Cache::lock('assets.automation.'.CurrentOrganisation::id(), 600);

                if (! $lock->get()) {
                    return;
                }

                try {
                    foreach (AutomationRule::query()->where('active', true)->orderBy('id')->get() as $rule) {
                        $every = AutomationCatalogue::CHECKS[$rule->check_key]['every'] ?? null;

                        if ($every === null || $rule->last_period === AutomationCatalogue::period($every, $now)) {
                            continue;
                        }

                        $ran += $this->run($rule, $now, false, null) !== null ? 1 : 0;
                    }
                } finally {
                    $lock->release();
                }
            });
        }

        return $ran;
    }

    private function run(AutomationRule $rule, CarbonImmutable $now, bool $dry, ?User $actor): ?AutomationRun
    {
        $check = AutomationCatalogue::CHECKS[$rule->check_key] ?? null;

        if ($check === null || self::$running) {
            return null;
        }

        $period = AutomationCatalogue::period($check['every'], $now);

        $record = new AutomationRun(['rule_id' => $rule->getKey(), 'check_key' => $rule->check_key, 'period_key' => $period, 'claim' => $dry ? null : $period, 'dry_run' => $dry, 'status' => 'running', 'started_at' => $now]);

        // Claim the period before asking anything: the unique claim is what lets only one run speak.
        try {
            $record->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        self::$running = true;

        try {
            [$status, $found, $told, $summary] = $this->perform($rule, $check, $now, $dry, $actor);
        } catch (Throwable $e) {
            report($e);
            [$status, $found, $told, $summary] = ['failed', 0, 0, 'The check could not be run ('.class_basename($e).').'];
        } finally {
            self::$running = false;
        }

        // A failed run gives its period back, so the next hour may try again (the breaker stops it after three).
        $record->forceFill(['status' => $status, 'claim' => $status === 'failed' ? null : $record->claim, 'found' => $found, 'told' => $told, 'summary' => mb_substr($summary, 0, 500), 'finished_at' => CarbonImmutable::now()])->save();

        if (! $dry) {
            $this->settle($rule, $status, $period);
        }

        $this->audit->record($dry ? 'automation.dry_run' : 'automation.ran', [
            'subject_type' => 'automation_rule', 'subject_id' => (int) $rule->getKey(), 'actor' => $dry ? $actor : null, 'source' => $dry ? 'web' : 'console',
            'after' => ['check' => $rule->check_key, 'period' => $period, 'status' => $status, 'found' => $found, 'told' => $told],
        ]);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $check
     * @return array{0: string, 1: int, 2: int, 3: string}
     */
    private function perform(AutomationRule $rule, array $check, CarbonImmutable $now, bool $dry, ?User $actor): array
    {
        $answer = $this->catalogue->evaluate($rule->check_key, $rule->param, $now);
        $found = $answer['found'];

        // Below the threshold the rule has nothing to say (a threshold of 0 means it always speaks, like a weekly summary).
        if ($rule->threshold > 0 && $found < $rule->threshold) {
            return ['quiet', $found, 0, $answer['summary'].' Below the threshold of '.$rule->threshold.', so nobody is told.'];
        }

        $people = NoticeEvents::people($check['audience'])->take(self::MAX_TOLD);
        $draft = null;

        if (! empty($check['makes_draft'])) {
            $author = $rule->enabled_by === null ? null : User::query()->find($rule->enabled_by);

            if ($author === null || ! $this->access->can($author, Permission::ReviewsGenerate)) {
                return ['skipped', $found, 0, 'The person who switched this on may no longer generate reviews, so the draft was not made. Switch the rule off and on again.'];
            }

            if ($dry) {
                return ['dry', $found, $people->count(), $answer['summary'].' (A dry run makes nothing.) '.$people->count().' people would be told.'];
            }

            $draft = $this->catalogue->makeDraft($author, $now);
            $answer['summary'] = $draft === null ? $answer['summary'] : "The draft review {$draft->reference} is ready to be written up.";
            $answer['url'] = $draft === null ? $answer['url'] : route('reviews.show', $draft);
        }

        if ($dry) {
            return ['dry', $found, $people->count(), $answer['summary'].' '.$people->count().' people would be told.'];
        }

        if ($people->isNotEmpty() && ($draft !== null || empty($check['makes_draft']) || $found > 0)) {
            Notification::send($people, new SupportNotice('automation.report', $check['label'], $answer['summary'], $answer['url']));
        }

        return ['done', $found, $people->count(), $answer['summary']];
    }

    private function settle(AutomationRule $rule, string $status, string $period): void
    {
        $fresh = AutomationRule::query()->whereKey($rule->getKey())->first();

        if ($fresh === null) {
            return;
        }

        if ($status === 'failed') {
            $fresh->forceFill(['failures' => $fresh->failures + 1, 'last_run_at' => now()])->save();

            if ($fresh->failures >= self::BREAKER) {
                $fresh->forceFill(['active' => false])->save();
                $this->audit->record('automation.switched_off', ['subject_type' => 'automation_rule', 'subject_id' => (int) $fresh->getKey(), 'actor' => null, 'reason' => 'Failed '.self::BREAKER.' runs in a row', 'after' => ['check' => $fresh->check_key]]);
                OperatorAlert::raise('An automation rule switched itself off', "The rule \"{$fresh->check_key}\" failed ".self::BREAKER.' runs in a row and was switched off.');
            }

            return;
        }

        $fresh->forceFill(['failures' => 0, 'last_period' => $period, 'last_run_at' => now()])->save();
    }
}
