<?php

namespace Tests\Feature\Operations;

use App\Jobs\RunBackup;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * P12 (spec section 48: "no critical operation should fail silently"): any queued job that gives up, and any scheduled command that fails, is
 * a critical alert (log line and, when ASSETS_ALERT_EMAIL is set, one e-mail an hour per subject). Before P12 only failed notices were.
 */
class FailureAlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_queued_job_that_gives_up_raises_an_operator_alert_whatever_the_job(): void
    {
        config(['assets.alerts.email' => 'ops@example.test']);
        Mail::fake();
        Log::spy();

        $job = \Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn(RunBackup::class);
        $job->shouldReceive('getJobId')->andReturn('42');
        $job->shouldReceive('getQueue')->andReturn('default');

        Event::dispatch(new JobFailed('database', $job, new \RuntimeException('disk full')));

        Log::shouldHaveReceived('critical')->withArgs(fn (string $subject, array $context) => str_contains($subject, 'RunBackup') && ! str_contains(json_encode($context), 'disk full'))->once();
    }

    public function test_a_scheduled_command_that_fails_raises_an_operator_alert(): void
    {
        config(['assets.alerts.email' => 'ops@example.test']);
        Log::spy();

        $task = new ScheduledEvent(app(CacheEventMutex::class), 'assets:backup');
        $task->description('Database backup and restore test');

        Event::dispatch(new ScheduledTaskFailed($task, new \RuntimeException('boom')));

        Log::shouldHaveReceived('critical')->withArgs(fn (string $subject) => str_contains($subject, 'Database backup and restore test'))->once();
    }
}
