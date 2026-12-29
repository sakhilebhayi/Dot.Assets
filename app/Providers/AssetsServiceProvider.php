<?php

declare(strict_types=1);

namespace App\Providers;

use App\Enums\Permission;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\ConditionAssessment;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\Disposal;
use App\Models\Incident;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\Movement;
use App\Models\PersonalAccessToken;
use App\Models\Problem;
use App\Models\ReconciliationException;
use App\Models\ReconciliationRun;
use App\Models\RegisterDocument;
use App\Models\RoleAssignment;
use App\Models\SupportCall;
use App\Models\User;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationProject;
use App\Models\WorkOrder;
use App\Policies\ApprovalRequestPolicy;
use App\Policies\AssetPolicy;
use App\Policies\AuditEntryPolicy;
use App\Policies\ConditionPolicy;
use App\Policies\DisposalPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\IncidentPolicy;
use App\Policies\MaintenancePolicy;
use App\Policies\MovementPolicy;
use App\Policies\ProblemPolicy;
use App\Policies\ReconciliationPolicy;
use App\Policies\RoleAssignmentPolicy;
use App\Policies\StructurePolicy;
use App\Policies\SupportCallPolicy;
use App\Policies\VerificationProjectPolicy;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Integrations\MissingSftp;
use App\Services\Integrations\PhpseclibSftp;
use App\Services\Integrations\SftpTransport;
use App\Services\Notifications\DeliveryLog;
use App\Services\Notifications\NoticeEvents;
use App\Services\Notifications\Sms\SmsChannel;
use App\Services\Security\SecurityLog;
use App\Services\Support\SupportDefaults;
use App\Support\BusinessTurn;
use App\Support\CurrentOrganisation;
use App\Support\OperatorAlert;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Dot.Assets' own wiring that must NOT live in a routes file (a throttle or alias registered there breaks `route:cache`).
 */
class AssetsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One resolver per request (or queue job), so a role change made in the request is seen by the next check in it.
        $this->app->scoped(AccessResolver::class);
        // The support calendar is built once per request, job or command run (it reads the hours and the holidays).
        $this->app->scoped(SupportDefaults::class);
        // The organisation's currency, read once per request, job or command.
        $this->app->scoped('assets.currency', fn () => new \ArrayObject);
        // P11: the real SFTP client when its library is installed; otherwise one that says it is missing (no source can be switched on).
        $this->app->bind(SftpTransport::class, fn () => PhpseclibSftp::installed() ? new PhpseclibSftp : new MissingSftp);
    }

    /** The id of the token a request carries, or the address when it has none (a session's "token" has no id). */
    private static function tokenKey(Request $request): string|int
    {
        $token = $request->user()?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token->getKey() : (string) $request->ip();
    }

    public function boot(): void
    {
        Event::listen(TransactionBeginning::class, function (TransactionBeginning $event): void {
            if ($event->connectionName === config('database.default')) {
                BusinessTurn::begin();
            }
        });

        Gate::policy(Asset::class, AssetPolicy::class);
        Gate::policy(RoleAssignment::class, RoleAssignmentPolicy::class);
        Gate::policy(ApprovalRequest::class, ApprovalRequestPolicy::class);
        Gate::policy(AuditEntry::class, AuditEntryPolicy::class);
        Gate::policy(VerificationProject::class, VerificationProjectPolicy::class);
        Gate::policy(VerificationDiscrepancy::class, VerificationProjectPolicy::class);
        Gate::policy(ReconciliationRun::class, ReconciliationPolicy::class);
        Gate::policy(ReconciliationException::class, ReconciliationPolicy::class);
        Gate::policy(Movement::class, MovementPolicy::class);
        Gate::policy(Disposal::class, DisposalPolicy::class);
        Gate::policy(SupportCall::class, SupportCallPolicy::class);
        Gate::policy(Incident::class, IncidentPolicy::class);
        Gate::policy(Problem::class, ProblemPolicy::class);
        Gate::policy(ConditionAssessment::class, ConditionPolicy::class);
        Gate::policy(WorkOrder::class, MaintenancePolicy::class);
        Gate::policy(MaintenancePlan::class, MaintenancePolicy::class);
        Gate::policy(RegisterDocument::class, DocumentPolicy::class);

        Notification::extend('sms', fn ($app) => $app->make(SmsChannel::class));

        // P11: the API's limits. Per token (the token id, not the address, so one office behind one address does not share a budget), with an address floor first.
        RateLimiter::for('assets-api-ip', fn (Request $r) => Limit::perMinute((int) config('assets.api.ip_per_minute'))->by('ip:'.$r->ip()));
        RateLimiter::for('assets-api', fn (Request $r) => Limit::perMinute((int) config('assets.api.per_minute'))->by('token:'.(self::tokenKey($r))));
        RateLimiter::for('assets-api-write', fn (Request $r) => Limit::perMinute((int) config('assets.api.writes_per_minute'))->by('write:'.(self::tokenKey($r))));

        // Operations (P9): the abilities the pages ask for to show or hide a control; the routes themselves are guarded by the permission middleware.
        Gate::define('operations-manage', fn (User $u) => app(AccessResolver::class)->can($u, Permission::OperationsManage));
        Gate::define('backups-manage', fn (User $u) => app(AccessResolver::class)->can($u, Permission::BackupsManage));
        Gate::define('integrations-manage', fn (User $u) => app(AccessResolver::class)->can($u, Permission::IntegrationsManage));
        Gate::define('automation-manage', fn (User $u) => app(AccessResolver::class)->can($u, Permission::AutomationManage));
        Gate::define('security-manage', fn (User $u) => app(AccessResolver::class)->can($u, Permission::SecurityManage));

        foreach ([Department::class, CostCentre::class, Location::class, AssetCategory::class, Custodian::class] as $model) {
            Gate::policy($model, StructurePolicy::class);
        }

        // Login and logout are on the spec's audit list. They belong to the company the person is working in, or to no company (chain 0).
        Event::listen(Login::class, fn (Login $event) => $this->auditSignIn('auth.login', $event->user));
        Event::listen(Logout::class, fn (Logout $event) => $this->auditSignIn('auth.logout', $event->user));

        // Failed sign-ins are a security event: the shared sign-in package logs `dotsso.error` with the reason whenever a hand-off from InfoDot is refused, and Laravel's own guard
        // raises Failed for a wrong password. Neither holds a secret: the reason (a code word) is all that is kept.
        Event::listen(MessageLogged::class, function (MessageLogged $event) {
            if ($event->message === 'dotsso.error') {
                app(SecurityLog::class)->record(SecurityLog::FAILED_SIGN_IN, null, 'InfoDot sign-in refused: '.(string) ($event->context['reason'] ?? 'unknown'));
            }
        });
        Event::listen(Failed::class, fn (Failed $event) => app(SecurityLog::class)->record(SecurityLog::FAILED_SIGN_IN, $event->user instanceof User ? $event->user : null, 'Sign-in refused'));

        // Who is told when something needs a decision or has been decided.
        NoticeEvents::register();

        // Every delivery attempt of a notice is logged (never its text); a failure is also a critical alert.
        Event::listen(NotificationSent::class, fn (NotificationSent $event) => app(DeliveryLog::class)->sent($event));
        Event::listen(NotificationFailed::class, fn (NotificationFailed $event) => app(DeliveryLog::class)->failed($event));

        // Spec section 48, "no critical operation should fail silently": ANY queued job that gives up is an alert (it is also a row in failed_jobs), named by its class and
        // never by what it was working on; and so is any scheduled command that fails. OperatorAlert sends at most one e-mail an hour per subject.
        Event::listen(JobFailed::class, function (JobFailed $event) {
            $name = class_basename($event->job->resolveName());
            $subject = str_contains($name, 'SendQueuedNotifications') ? 'A notice failed every retry' : 'A queued job failed every retry: '.$name;
            OperatorAlert::raise($subject, 'Queue job '.$event->job->getJobId().' on "'.$event->job->getQueue().'" gave up: '.class_basename($event->exception).'. See failed_jobs on the host.');
        });

        Event::listen(ScheduledTaskFailed::class, function (ScheduledTaskFailed $event) {
            $what = $event->task->description ?: (string) $event->task->command;
            OperatorAlert::raise('A scheduled task failed: '.$what, 'The scheduled task "'.$what.'" failed: '.class_basename($event->exception).'. See the cron log on the host.');
        });

        // Reverse proxies in front of the app (TRUSTED_PROXIES); empty means none, so a forwarded header is never believed.
        if (($proxies = config('security.trusted_proxies', [])) !== []) {
            TrustProxies::at($proxies);
        }
    }

    private function auditSignIn(string $action, mixed $user): void
    {
        if (! $user instanceof User) {
            return;
        }

        try {
            $team = CurrentOrganisation::forUser($user);

            app(AuditLog::class)->record($action, ['organisation_id' => $team?->getKey(), 'actor' => $user, 'subject_type' => 'user', 'subject_id' => $user->getKey()]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
