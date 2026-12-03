<?php

namespace Tests\Feature;

use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

class EssentialCronTest extends TestCase
{
    /**
     * Every scheduled artisan command, classified. Nothing is scheduled yet; the first command added must be placed in one of the lists. Owner rule 2026-11-27: while the ecosystem is built only work
     * that sends email or notifications runs. A command that notifies (itself or through what it calls) must be in NOTIFIES and
     * must stay essential; one that sends nothing goes in SILENT and stays paused. A new scheduled command that is in neither
     * list fails test_every_scheduled_command_is_classified, so nobody can add a job without deciding which side it is on.
     */
    private const NOTIFIES = [
        'assets:support-evaluate' => 'support service-level warnings and breaches, auto-close of resolved calls',
    ];

    private const SILENT = [
        // none yet
    ];

    /** @return array<int, array{0: string, 1: Event}> */
    private function scheduledCommands(): array
    {
        $out = [];

        foreach (app(Schedule::class)->events() as $event) {
            $command = (string) ($event->command ?? '');
            $this->assertMatchesRegularExpression("/'?artisan'?\\s+([a-z0-9:-]+)/", $command, 'Every scheduled job is an artisan command: '.$command);
            preg_match("/'?artisan'?\\s+([a-z0-9:-]+)/", $command, $m);
            $out[] = [$m[1], $event];
        }

        return $out;
    }

    public function test_every_scheduled_command_is_classified(): void
    {
        foreach ($this->scheduledCommands() as [$name]) {
            $this->assertTrue(
                array_key_exists($name, self::NOTIFIES) || array_key_exists($name, self::SILENT),
                "Scheduled command '{$name}' is not classified. Add it to NOTIFIES (and config/dot_cron.php essential) if it sends email or notifications, otherwise to SILENT."
            );
        }

        $this->assertSame([], array_values(array_intersect(array_keys(self::NOTIFIES), array_keys(self::SILENT))));
    }

    public function test_every_notifying_command_runs_and_every_silent_one_is_paused_under_the_owner_rule(): void
    {
        config(['dot_cron.essential_only' => true]);
        $seen = [];

        foreach ($this->scheduledCommands() as [$name, $event]) {
            $seen[] = $name;

            if (array_key_exists($name, self::NOTIFIES)) {
                $this->assertTrue(EssentialCron::isEssential($event), "'{$name}' sends notifications (".self::NOTIFIES[$name].') so it must be in dot_cron.essential.');
            } else {
                $this->assertFalse(EssentialCron::isEssential($event), "'{$name}' sends nothing, so it stays paused under the owner rule.");
            }
        }

        foreach (array_keys(self::NOTIFIES) as $name) {
            $this->assertContains($name, $seen, "'{$name}' notifies and is classified, but is not scheduled.");
        }

        $this->assertIsArray(config('dot_cron.essential'));
    }

    public function test_every_named_email_job_is_still_scheduled(): void
    {
        $labels = collect(app(Schedule::class)->events())
            ->map(fn ($event) => strtolower(($event->command ?? '').' '.($event->description ?? '')));

        $this->assertIsArray(config('dot_cron.essential'));

        foreach ((array) config('dot_cron.essential') as $needle) {
            $this->assertTrue(
                $labels->contains(fn (string $label): bool => str_contains($label, strtolower((string) $needle))),
                "dot_cron.essential names '{$needle}' but no scheduled job matches it."
            );
        }
    }

    public function test_non_email_jobs_are_skipped_while_essential_only_is_on(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        foreach ($schedule->events() as $event) {
            if (! EssentialCron::isEssential($event)) {
                $this->assertFalse($event->filtersPass($this->app), ($event->description ?: $event->command).' must be paused.');
            }
        }

        $this->assertNotEmpty(EssentialCron::needles());
    }

    public function test_the_status_command_reports_the_switch(): void
    {
        config(['dot_cron.essential_only' => false]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('OFF (everything runs)')->assertSuccessful();

        config(['dot_cron.essential_only' => true]);
        $this->artisan('dot:cron-status')->expectsOutputToContain('ON (non-email jobs paused)')->assertSuccessful();
    }
}
