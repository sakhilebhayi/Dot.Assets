<?php

use App\Http\Controllers\Account\NotificationPreferenceController;
use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\Auth\SignInEntryController;
use App\Http\Controllers\Automation\AutomationController;
use App\Http\Controllers\Condition\ConditionController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Disposal\DisposalController;
use App\Http\Controllers\Documents\DocumentController;
use App\Http\Controllers\Governance\ChangeController;
use App\Http\Controllers\Governance\ContractController;
use App\Http\Controllers\Governance\GovernanceDashboardController;
use App\Http\Controllers\Governance\RatingController;
use App\Http\Controllers\Governance\ReleaseController;
use App\Http\Controllers\Governance\ReviewController;
use App\Http\Controllers\Governance\TimesheetController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Integrations\ImportSourceController;
use App\Http\Controllers\Integrations\IntegrationsController;
use App\Http\Controllers\Integrations\WebhookController;
use App\Http\Controllers\Maintenance\MaintenanceController;
use App\Http\Controllers\Movement\MovementController;
use App\Http\Controllers\NotFoundController;
use App\Http\Controllers\Operations\NotificationAdminController;
use App\Http\Controllers\Operations\OperationsController;
use App\Http\Controllers\Operations\SecurityController;
use App\Http\Controllers\ReadyController;
use App\Http\Controllers\Reconciliation\ExceptionController;
use App\Http\Controllers\Reconciliation\RulesController;
use App\Http\Controllers\Reconciliation\RunController;
use App\Http\Controllers\Register\AccessController;
use App\Http\Controllers\Register\ApprovalController;
use App\Http\Controllers\Register\AssetController;
use App\Http\Controllers\Register\AssetFromFinanceController;
use App\Http\Controllers\Register\AssetStateController;
use App\Http\Controllers\Register\AuditController;
use App\Http\Controllers\Register\DataQualityController;
use App\Http\Controllers\Register\ImportController;
use App\Http\Controllers\Register\StructureController;
use App\Http\Controllers\Reports\DashboardController as ReportDashboardController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Reports\SavedReportController;
use App\Http\Controllers\Search\SearchController;
use App\Http\Controllers\Support\CallController;
use App\Http\Controllers\Support\IncidentController;
use App\Http\Controllers\Support\MonitorController;
use App\Http\Controllers\Support\ProblemController;
use App\Http\Controllers\Support\SettingsController;
use App\Http\Controllers\Verification\DiscrepancyController;
use App\Http\Controllers\Verification\ProjectController;
use App\Http\Controllers\Verification\StationController;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Models\User;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laravel\Jetstream\Jetstream;

// Health for the deploy smoke test and uptime monitors: /up is "alive and the database answers", /ready adds "migrated".
Route::get('/up', HealthController::class)->name('health');
Route::get('/ready', ReadyController::class)->name('ready');

Route::get('/', HomeController::class)->name('home');

// The InfoDot hand-off receiver (the fallback to the shared sign-in package), and the entry that keeps the page a person was on.
Route::post('/auth/ecosystem', [EcosystemAuthController::class, 'handle'])
    ->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\PreventRequestForgery', 'Illuminate\Foundation\Http\Middleware\VerifyCsrfToken', 'Illuminate\Foundation\Http\Middleware\ValidateCsrfToken'])->middleware('throttle:10,1')->name('ecosystem.auth');
Route::get('/auth/ecosystem', [EcosystemAuthController::class, 'legacy']);
Route::get('/sign-in', SignInEntryController::class)->middleware('throttle:60,1,sign-in-entry')->name('sign-in');

// Content-Security-Policy violation reports. The browser posts these by itself, so there is no session, no cookie, no CSRF token and no user.
Route::post('/csp-report', CspReportController::class)
    ->middleware('throttle:60,1,csp-report')
    ->withoutMiddleware([
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
    ])
    ->name('csp.report');

// The one-click unsubscribe in a mail (and its List-Unsubscribe header): a signed address, no sign-in, no token. It switches one category's e-mail off and nothing else.
Route::match(['get', 'post'], '/notifications/unsubscribe/{user}/{category}', [NotificationPreferenceController::class, 'unsubscribe'])
    ->middleware(['signed', 'throttle:30,1,unsubscribe'])->where('category', '[a-z]+')->whereNumber('user')->name('notifications.unsubscribe');

// Jetstream's termsAndPrivacyPolicy feature covers terms.show and policy.show; a cookie policy has no Jetstream equivalent, so it is wired by hand with the same Markdown source.
Route::get('/cookies', function () {
    return view('cookies', [
        'cookies' => Str::markdown(file_get_contents(Jetstream::localizedMarkdownPath('cookies.md'))),
    ]);
})->name('cookies');

Route::middleware([
    'auth:sanctum',
    config('jetstream.auth_session'),
    'verified',
    // R-81: the person's companies follow InfoDot during the session (off unless DOTCONNECT_ENABLED), ahead of the company check and of `organisation`, which then
    // read a company the person still has. The public pages, the hand-off receiver, the unsubscribe link, the health checks and the API are deliberately outside.
    FollowBusinessContext::class,
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    // A person's own notices and choices (P9). No permission: it is about the person, not the register.
    Route::get('/account/notifications', [NotificationPreferenceController::class, 'edit'])->name('account.notifications');
    Route::put('/account/notifications', [NotificationPreferenceController::class, 'update'])->name('account.notifications.update');
    Route::post('/account/notifications/read', [NotificationPreferenceController::class, 'readAll'])->name('account.notifications.read');
    Route::post('/account/sms', [NotificationPreferenceController::class, 'smsStart'])->middleware('throttle:6,10,sms-start')->name('account.sms.start');
    Route::post('/account/sms/confirm', [NotificationPreferenceController::class, 'smsConfirm'])->middleware('throttle:10,10,sms-confirm')->name('account.sms.confirm');
    Route::delete('/account/sms', [NotificationPreferenceController::class, 'smsRemove'])->name('account.sms.remove');

    // The register (P1). Every route names the permission its door needs (`permission:`); the policy then checks the one record. tests/Feature/Access/PermissionMatrixTest
    // fails if a route here has no permission or the matrix of roles changes without the golden file.
    Route::middleware('organisation')->group(function () {
        Route::middleware('permission:assets.view')->group(function () {
            Route::get('/assets', [AssetController::class, 'index'])->name('assets.index');
            Route::get('/assets/{asset}', [AssetController::class, 'show'])->whereNumber('asset')->name('assets.show');
            Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
        });
        Route::middleware('permission:assets.create')->group(function () {
            Route::get('/assets/new', [AssetController::class, 'create'])->name('assets.create');
            Route::post('/assets', [AssetController::class, 'store'])->name('assets.store');
            // Equipment delivered on an order in Dot.Finance (404 unless ASSETS_FROM_FINANCE_ENABLED).
            Route::get('/assets/new/from-finance/{uuid}', [AssetFromFinanceController::class, 'create'])->whereUuid('uuid')->name('assets.from-finance.create');
            Route::post('/assets/new/from-finance/{uuid}', [AssetFromFinanceController::class, 'store'])->whereUuid('uuid')->name('assets.from-finance.store');
        });
        Route::middleware('permission:assets.update')->group(function () {
            Route::get('/assets/{asset}/edit', [AssetController::class, 'edit'])->whereNumber('asset')->name('assets.edit');
            Route::put('/assets/{asset}', [AssetController::class, 'update'])->whereNumber('asset')->name('assets.update');
        });
        Route::post('/assets/{asset}/transition', [AssetStateController::class, 'transition'])->whereNumber('asset')->middleware('permission:assets.transition')->name('assets.transition');
        Route::middleware('permission:assets.archive')->group(function () {
            Route::post('/assets/{asset}/archive', [AssetStateController::class, 'archive'])->whereNumber('asset')->name('assets.archive');
            Route::post('/assets/{asset}/restore', [AssetStateController::class, 'restore'])->whereNumber('asset')->name('assets.restore');
        });
        Route::get('/assets-export', [AssetController::class, 'export'])->middleware('permission:assets.export')->name('assets.export');
        Route::post('/approvals/{approvalRequest}/decide', [ApprovalController::class, 'decide'])->whereNumber('approvalRequest')->middleware('permission:assets.approve')->name('approvals.decide');

        Route::middleware('permission:structure.view')->group(function () {
            Route::redirect('/structure', '/structure/departments')->name('structure.home');
            Route::get('/structure/{kind}', [StructureController::class, 'index'])->name('structure.index');
        });
        Route::middleware('permission:structure.manage')->group(function () {
            Route::post('/structure/categories/starter-packs/{pack}', [StructureController::class, 'starterPack'])->whereAlpha('pack')->name('structure.starter-pack');
            Route::get('/structure/{kind}/new', [StructureController::class, 'create'])->name('structure.create');
            Route::post('/structure/{kind}', [StructureController::class, 'store'])->name('structure.store');
            Route::get('/structure/{kind}/{id}/edit', [StructureController::class, 'edit'])->whereNumber('id')->name('structure.edit');
            Route::put('/structure/{kind}/{id}', [StructureController::class, 'update'])->whereNumber('id')->name('structure.update');
            Route::post('/structure/{kind}/{id}/archive', [StructureController::class, 'archive'])->whereNumber('id')->name('structure.archive');
            Route::post('/structure/{kind}/{id}/restore', [StructureController::class, 'restore'])->whereNumber('id')->name('structure.restore');
        });

        Route::get('/access', [AccessController::class, 'index'])->middleware('permission:access.view')->name('access.index');
        Route::middleware('permission:access.manage')->group(function () {
            Route::post('/access', [AccessController::class, 'store'])->name('access.store');
            Route::delete('/access/{assignment}', [AccessController::class, 'destroy'])->whereNumber('assignment')->name('access.destroy');
        });

        // Imports (P2). Reading is `imports.view`; uploading, mapping, checking, submitting and cancelling are `imports.upload`; a second person decides with
        // `imports.approve`; an applied import is undone with `imports.rollback`. The policy repeats each check for the whole organisation.
        Route::middleware('permission:imports.view')->group(function () {
            Route::get('/imports', [ImportController::class, 'index'])->name('imports.index');
            Route::get('/imports/{batch}', [ImportController::class, 'show'])->whereNumber('batch')->name('imports.show');
            Route::get('/imports/{batch}/status', [ImportController::class, 'status'])->whereNumber('batch')->name('imports.status');
            Route::get('/imports/{batch}/report', [ImportController::class, 'report'])->whereNumber('batch')->name('imports.report');
        });
        Route::middleware('permission:imports.upload')->group(function () {
            Route::get('/imports/new', [ImportController::class, 'create'])->name('imports.create');
            Route::get('/imports/template/{kind}', [ImportController::class, 'template'])->name('imports.template');
            Route::post('/imports', [ImportController::class, 'store'])->name('imports.store');
            Route::get('/imports/{batch}/mapping', [ImportController::class, 'mapping'])->whereNumber('batch')->name('imports.mapping');
            Route::post('/imports/{batch}/mapping', [ImportController::class, 'saveMapping'])->whereNumber('batch')->name('imports.mapping.save');
            Route::post('/imports/{batch}/sheet', [ImportController::class, 'sheet'])->whereNumber('batch')->name('imports.sheet');
            Route::post('/imports/{batch}/validate', [ImportController::class, 'validateBatch'])->whereNumber('batch')->name('imports.validate');
            Route::post('/imports/{batch}/submit', [ImportController::class, 'submit'])->whereNumber('batch')->name('imports.submit');
            Route::post('/imports/{batch}/cancel', [ImportController::class, 'cancel'])->whereNumber('batch')->name('imports.cancel');
        });
        Route::post('/imports/{batch}/decide', [ImportController::class, 'decide'])->whereNumber('batch')->middleware('permission:imports.approve')->name('imports.decide');
        Route::post('/imports/{batch}/rollback', [ImportController::class, 'rollback'])->whereNumber('batch')->middleware('permission:imports.rollback')->name('imports.rollback');
        Route::get('/quality', [DataQualityController::class, 'index'])->middleware('permission:quality.view')->name('quality.index');

        // Verification (P3). Seeing projects is `verification.view` (a verifier sees only the ones they are assigned to); drafting, starting and closing one is
        // `verification.manage`; scanning is `verification.perform` and only for a running project the person is assigned to; deciding findings and approving the
        // results is `verification.review`; the close-out report is `verification.report`. The policy repeats each check for the record.
        Route::middleware('permission:verification.view')->group(function () {
            Route::get('/verification', [ProjectController::class, 'index'])->name('verification.index');
            Route::get('/verification/{project}', [ProjectController::class, 'show'])->whereNumber('project')->name('verification.show');
            Route::get('/verification/photos/{photo}', [StationController::class, 'image'])->whereNumber('photo')->name('verification.photos.show');
        });
        Route::middleware('permission:verification.manage')->group(function () {
            Route::get('/verification/new', [ProjectController::class, 'create'])->name('verification.create');
            Route::post('/verification', [ProjectController::class, 'store'])->name('verification.store');
            Route::get('/verification/{project}/edit', [ProjectController::class, 'edit'])->whereNumber('project')->name('verification.edit');
            Route::put('/verification/{project}', [ProjectController::class, 'update'])->whereNumber('project')->name('verification.update');
            Route::post('/verification/{project}/verifiers', [ProjectController::class, 'verifiers'])->whereNumber('project')->name('verification.verifiers');
            Route::post('/verification/{project}/activate', [ProjectController::class, 'activate'])->whereNumber('project')->name('verification.activate');
            Route::post('/verification/{project}/close', [ProjectController::class, 'close'])->whereNumber('project')->name('verification.close');
        });
        Route::middleware('permission:verification.perform')->group(function () {
            Route::get('/verification/{project}/station', [StationController::class, 'show'])->whereNumber('project')->name('verification.station');
            Route::get('/verification/{project}/manifest', [StationController::class, 'manifest'])->whereNumber('project')->name('verification.manifest');
            Route::post('/verification/sync', [StationController::class, 'sync'])->middleware('throttle:120,1')->name('verification.sync');
            Route::post('/verification/records/{record}/photos', [StationController::class, 'photo'])->whereNumber('record')->middleware('throttle:120,1')->name('verification.photos.store');
        });
        Route::middleware('permission:verification.review')->group(function () {
            Route::post('/verification/{project}/review', [ProjectController::class, 'review'])->whereNumber('project')->name('verification.review');
            Route::post('/verification/discrepancies/{discrepancy}/decide', [DiscrepancyController::class, 'decide'])->whereNumber('discrepancy')->name('verification.discrepancies.decide');
        });
        Route::middleware('permission:verification.report')->group(function () {
            Route::get('/verification/{project}/report', [ProjectController::class, 'report'])->whereNumber('project')->name('verification.report');
            Route::get('/verification/{project}/report.csv', [ProjectController::class, 'export'])->whereNumber('project')->name('verification.export');
        });

        // Reconciliation (P4). Seeing runs and cases is `reconciliation.view`; starting a run is `.run`; giving a case an owner and proposing how it ends is `.work`;
        // deciding a proposal is `.decide`; signing a run off is `.signoff`; the matching rules are `.configure`; the CSV downloads are `.export`. Every one is for the
        // whole organisation, and the policy repeats the check.
        Route::middleware('permission:reconciliation.view')->group(function () {
            Route::get('/reconciliation', [RunController::class, 'index'])->name('reconciliation.index');
            Route::get('/reconciliation/runs/{run}', [RunController::class, 'show'])->whereNumber('run')->name('reconciliation.runs.show');
            Route::get('/reconciliation/runs/{run}/status', [RunController::class, 'status'])->whereNumber('run')->name('reconciliation.runs.status');
            Route::get('/reconciliation/cases/{exception}', [ExceptionController::class, 'show'])->whereNumber('exception')->name('reconciliation.cases.show');
        });
        Route::post('/reconciliation/runs', [RunController::class, 'store'])->middleware('permission:reconciliation.run')->name('reconciliation.runs.store');
        Route::middleware('permission:reconciliation.work')->group(function () {
            Route::post('/reconciliation/cases/{exception}/assign', [ExceptionController::class, 'assign'])->whereNumber('exception')->name('reconciliation.cases.assign');
            Route::post('/reconciliation/cases/{exception}/propose', [ExceptionController::class, 'propose'])->whereNumber('exception')->name('reconciliation.cases.propose');
            Route::post('/reconciliation/runs/{run}/bulk', [ExceptionController::class, 'bulk'])->whereNumber('run')->name('reconciliation.runs.bulk');
        });
        Route::post('/reconciliation/cases/{exception}/decide', [ExceptionController::class, 'decide'])->whereNumber('exception')->middleware('permission:reconciliation.decide')->name('reconciliation.cases.decide');
        Route::post('/reconciliation/runs/{run}/signoff', [RunController::class, 'signoff'])->whereNumber('run')->middleware('permission:reconciliation.signoff')->name('reconciliation.runs.signoff');
        Route::get('/reconciliation/runs/{run}/export', [RunController::class, 'export'])->whereNumber('run')->middleware('permission:reconciliation.export')->name('reconciliation.runs.export');
        Route::middleware('permission:reconciliation.configure')->group(function () {
            Route::get('/reconciliation-rules', [RulesController::class, 'edit'])->name('reconciliation.rules');
            Route::put('/reconciliation-rules', [RulesController::class, 'update'])->name('reconciliation.rules.update');
        });

        // Movement (P5). Seeing movements is `movements.view` (only those with an asset the person may see); requesting, sending off, cancelling and attaching a document is
        // `movements.request`; a second person decides with `movements.approve`; arrival is confirmed with `movements.receive` (the receiving custodian, when they sign in, is the
        // only one who can); the register is `movements.export`. The policy repeats each check for every asset in the movement.
        Route::middleware('permission:movements.view')->group(function () {
            Route::get('/movements', [MovementController::class, 'index'])->name('movements.index');
            Route::get('/movements/documents/{document}', [MovementController::class, 'document'])->whereNumber('document')->name('movements.documents.show');
            Route::get('/movements/{movement}', [MovementController::class, 'show'])->whereNumber('movement')->name('movements.show');
        });
        Route::middleware('permission:movements.request')->group(function () {
            Route::get('/movements/new', [MovementController::class, 'create'])->name('movements.create');
            Route::post('/movements', [MovementController::class, 'store'])->name('movements.store');
            Route::post('/movements/{movement}/dispatch', [MovementController::class, 'dispatch'])->whereNumber('movement')->name('movements.dispatch');
            Route::post('/movements/{movement}/cancel', [MovementController::class, 'cancel'])->whereNumber('movement')->name('movements.cancel');
            Route::post('/movements/{movement}/documents', [MovementController::class, 'attach'])->whereNumber('movement')->name('movements.attach');
        });
        Route::post('/movements/{movement}/decide', [MovementController::class, 'decide'])->whereNumber('movement')->middleware('permission:movements.approve')->name('movements.decide');
        Route::middleware('permission:movements.receive')->group(function () {
            Route::post('/movements/{movement}/scan', [MovementController::class, 'scan'])->whereNumber('movement')->name('movements.scan');
            Route::post('/movements/{movement}/complete', [MovementController::class, 'complete'])->whereNumber('movement')->name('movements.complete');
        });
        Route::get('/movements-export', [MovementController::class, 'export'])->middleware('permission:movements.export')->name('movements.export');

        // Condition (P5). Seeing assessments and what is due is `conditions.view`; recording one is `conditions.assess` (for the asset in hand); the scale and the intervals are
        // `conditions.configure`, for the whole organisation.
        Route::middleware('permission:conditions.view')->group(function () {
            Route::get('/conditions', [ConditionController::class, 'index'])->name('conditions.index');
            Route::get('/conditions/photos/{photo}', [ConditionController::class, 'photo'])->whereNumber('photo')->name('conditions.photos.show');
        });
        Route::middleware('permission:conditions.assess')->group(function () {
            Route::get('/conditions/assets/{asset}', [ConditionController::class, 'assess'])->whereNumber('asset')->name('conditions.assess');
            Route::post('/conditions/assets/{asset}', [ConditionController::class, 'store'])->whereNumber('asset')->name('conditions.store');
        });
        Route::middleware('permission:conditions.configure')->group(function () {
            Route::get('/conditions-settings', [ConditionController::class, 'settings'])->name('conditions.settings');
            Route::put('/conditions-settings', [ConditionController::class, 'updateSettings'])->name('conditions.settings.update');
        });

        // Disposal (P5). Seeing disposals is `disposals.view`; requesting, cancelling and attaching a document is `disposals.request`; the asset side decides with
        // `disposals.approve` and finance with `disposals.approve_finance` (two different people, neither the requester); `disposals.complete` records that it was carried out.
        Route::middleware('permission:disposals.view')->group(function () {
            Route::get('/disposals', [DisposalController::class, 'index'])->name('disposals.index');
            Route::get('/disposals/documents/{document}', [DisposalController::class, 'document'])->whereNumber('document')->name('disposals.documents.show');
            Route::get('/disposals/{disposal}', [DisposalController::class, 'show'])->whereNumber('disposal')->name('disposals.show');
        });
        Route::middleware('permission:disposals.request')->group(function () {
            Route::get('/disposals/new', [DisposalController::class, 'create'])->name('disposals.create');
            Route::post('/disposals', [DisposalController::class, 'store'])->name('disposals.store');
            Route::post('/disposals/{disposal}/cancel', [DisposalController::class, 'cancel'])->whereNumber('disposal')->name('disposals.cancel');
            Route::post('/disposals/{disposal}/documents', [DisposalController::class, 'attach'])->whereNumber('disposal')->name('disposals.attach');
        });
        Route::post('/disposals/{disposal}/decide-asset', [DisposalController::class, 'decideAsset'])->whereNumber('disposal')->middleware('permission:disposals.approve')->name('disposals.decide-asset');
        Route::post('/disposals/{disposal}/decide-finance', [DisposalController::class, 'decideFinance'])->whereNumber('disposal')->middleware('permission:disposals.approve_finance')->name('disposals.decide-finance');
        Route::post('/disposals/{disposal}/complete', [DisposalController::class, 'complete'])->whereNumber('disposal')->middleware('permission:disposals.complete')->name('disposals.complete');
        Route::get('/disposals-export', [DisposalController::class, 'export'])->middleware('permission:disposals.export')->name('disposals.export');

        // Support (P6). Every person with a role opens the support area (`support.access`) and sees the calls they logged; the policy decides the rest per call.
        // Logging is `support.create`; working a call is `support.work` (and its line); giving it to someone else is `support.assign`; handing it up is `support.escalate`;
        // the monitoring page and the incident list are `support.view`; the settings are `support.configure`; major incidents are run with `incidents.manage` and problems
        // with `problems.manage`.
        Route::middleware('permission:support.access')->group(function () {
            Route::get('/support', [CallController::class, 'index'])->name('support.index');
            Route::get('/support/documents/{document}', [CallController::class, 'document'])->whereNumber('document')->name('support.documents.show');
            Route::get('/support/{call}', [CallController::class, 'show'])->whereNumber('call')->name('support.show');
            Route::post('/support/{call}/comment', [CallController::class, 'comment'])->whereNumber('call')->middleware('throttle:60,1')->name('support.comment');
            Route::post('/support/{call}/attach', [CallController::class, 'attach'])->whereNumber('call')->middleware('throttle:30,1')->name('support.attach');
            Route::post('/support/{call}/confirm', [CallController::class, 'confirm'])->whereNumber('call')->name('support.confirm');
            Route::post('/support/{call}/reopen', [CallController::class, 'reopen'])->whereNumber('call')->name('support.reopen');
            Route::post('/support/{call}/cancel', [CallController::class, 'cancel'])->whereNumber('call')->name('support.cancel');
        });
        Route::middleware('permission:support.create')->group(function () {
            Route::get('/support/new', [CallController::class, 'create'])->name('support.create');
            Route::post('/support', [CallController::class, 'store'])->middleware('throttle:30,1')->name('support.store');
        });
        Route::middleware('permission:support.work')->group(function () {
            Route::post('/support/{call}/start', [CallController::class, 'start'])->whereNumber('call')->name('support.start');
            Route::post('/support/{call}/wait', [CallController::class, 'wait'])->whereNumber('call')->name('support.wait');
            Route::post('/support/{call}/resume', [CallController::class, 'resume'])->whereNumber('call')->name('support.resume');
            Route::post('/support/{call}/resolve', [CallController::class, 'resolve'])->whereNumber('call')->name('support.resolve');
            Route::post('/support/{call}/note', [CallController::class, 'note'])->whereNumber('call')->name('support.note');
            Route::post('/support/{call}/priority', [CallController::class, 'priority'])->whereNumber('call')->name('support.priority');
        });
        Route::post('/support/{call}/assign', [CallController::class, 'assign'])->whereNumber('call')->middleware('permission:support.assign')->name('support.assign');
        Route::post('/support/{call}/escalate', [CallController::class, 'escalate'])->whereNumber('call')->middleware('permission:support.escalate')->name('support.escalate');
        Route::get('/support/monitor', MonitorController::class)->middleware('permission:support.view')->name('support.monitor');
        Route::get('/support/export', [CallController::class, 'export'])->middleware('permission:support.export')->name('support.export');
        Route::middleware('permission:support.configure')->group(function () {
            Route::get('/support/settings', [SettingsController::class, 'edit'])->name('support.settings');
            Route::put('/support/settings/hours', [SettingsController::class, 'hours'])->name('support.settings.hours');
            Route::post('/support/settings/holidays', [SettingsController::class, 'addHoliday'])->name('support.settings.holidays.store');
            Route::post('/support/settings/holidays/{holiday}/confirm', [SettingsController::class, 'confirmHoliday'])->whereNumber('holiday')->name('support.settings.holidays.confirm');
            Route::delete('/support/settings/holidays/{holiday}', [SettingsController::class, 'removeHoliday'])->whereNumber('holiday')->name('support.settings.holidays.destroy');
            Route::put('/support/settings/policies/{policy}', [SettingsController::class, 'policy'])->whereNumber('policy')->name('support.settings.policies.update');
        });

        Route::middleware('permission:support.view')->group(function () {
            Route::get('/incidents', [IncidentController::class, 'index'])->name('incidents.index');
            Route::get('/incidents/{incident}', [IncidentController::class, 'show'])->whereNumber('incident')->name('incidents.show');
        });
        Route::middleware('permission:incidents.manage')->group(function () {
            Route::post('/incidents', [IncidentController::class, 'store'])->name('incidents.store');
            Route::post('/incidents/{incident}/updates', [IncidentController::class, 'update'])->whereNumber('incident')->name('incidents.updates.store');
            Route::post('/incidents/{incident}/status', [IncidentController::class, 'status'])->whereNumber('incident')->name('incidents.status');
            Route::post('/incidents/{incident}/calls', [IncidentController::class, 'link'])->whereNumber('incident')->name('incidents.link');
            Route::delete('/incidents/{incident}/calls/{call}', [IncidentController::class, 'unlink'])->whereNumber(['incident', 'call'])->name('incidents.unlink');
            Route::post('/incidents/{incident}/review', [IncidentController::class, 'review'])->whereNumber('incident')->name('incidents.review');
        });

        Route::middleware('permission:problems.view')->group(function () {
            Route::get('/problems', [ProblemController::class, 'index'])->name('problems.index');
            Route::get('/problems/{problem}', [ProblemController::class, 'show'])->whereNumber('problem')->name('problems.show');
        });
        Route::middleware('permission:problems.manage')->group(function () {
            Route::post('/problems', [ProblemController::class, 'store'])->name('problems.store');
            Route::put('/problems/{problem}', [ProblemController::class, 'update'])->whereNumber('problem')->name('problems.update');
            Route::post('/problems/{problem}/status', [ProblemController::class, 'status'])->whereNumber('problem')->name('problems.status');
            Route::post('/problems/{problem}/owner', [ProblemController::class, 'owner'])->whereNumber('problem')->name('problems.owner');
            Route::post('/problems/{problem}/calls', [ProblemController::class, 'link'])->whereNumber('problem')->name('problems.link');
            Route::delete('/problems/{problem}/calls/{call}', [ProblemController::class, 'unlink'])->whereNumber(['problem', 'call'])->name('problems.unlink');
        });

        // Governance (P7). Change requests are `changes.*` (the approver set per type is data: see ChangePolicy), releases and their user tests `releases.*`, contracts
        // `contracts.*`, timesheets `timesheets.*`, the quarterly SLA review `reviews.*` and the executive dashboard `governance.view`. A requester rates their own
        // finished call through the support area (`support.access`); the service refuses everyone else.
        Route::post('/support/{call}/rating', [RatingController::class, 'store'])->whereNumber('call')->middleware(['permission:support.access', 'throttle:30,1'])->name('support.rating');

        Route::get('/governance', GovernanceDashboardController::class)->middleware('permission:governance.view')->name('governance.index');

        Route::middleware('permission:changes.view')->group(function () {
            Route::get('/changes', [ChangeController::class, 'index'])->name('changes.index');
            Route::get('/changes/{change}', [ChangeController::class, 'show'])->whereNumber('change')->name('changes.show');
        });
        Route::middleware('permission:changes.request')->group(function () {
            Route::get('/changes/new', [ChangeController::class, 'create'])->name('changes.create');
            Route::post('/changes', [ChangeController::class, 'store'])->middleware('throttle:30,1')->name('changes.store');
            Route::get('/changes/{change}/edit', [ChangeController::class, 'edit'])->whereNumber('change')->name('changes.edit');
            Route::put('/changes/{change}', [ChangeController::class, 'update'])->whereNumber('change')->name('changes.update');
            Route::post('/changes/{change}/submit', [ChangeController::class, 'submit'])->whereNumber('change')->name('changes.submit');
            Route::post('/changes/{change}/withdraw', [ChangeController::class, 'withdraw'])->whereNumber('change')->name('changes.withdraw');
            Route::post('/changes/{change}/rework', [ChangeController::class, 'rework'])->whereNumber('change')->name('changes.rework');
            Route::post('/changes/{change}/cancel', [ChangeController::class, 'cancel'])->whereNumber('change')->name('changes.cancel');
        });
        Route::post('/changes/{change}/decide', [ChangeController::class, 'decide'])->whereNumber('change')->middleware('permission:changes.approve')->name('changes.decide');
        Route::middleware('permission:changes.implement')->group(function () {
            Route::post('/changes/{change}/schedule', [ChangeController::class, 'schedule'])->whereNumber('change')->name('changes.schedule');
            Route::post('/changes/{change}/unschedule', [ChangeController::class, 'unschedule'])->whereNumber('change')->name('changes.unschedule');
            Route::post('/changes/{change}/start', [ChangeController::class, 'start'])->whereNumber('change')->name('changes.start');
            Route::post('/changes/{change}/implemented', [ChangeController::class, 'implemented'])->whereNumber('change')->name('changes.implemented');
            Route::post('/changes/{change}/review', [ChangeController::class, 'review'])->whereNumber('change')->name('changes.review');
            Route::post('/changes/{change}/close', [ChangeController::class, 'close'])->whereNumber('change')->name('changes.close');
        });
        Route::middleware('permission:changes.configure')->group(function () {
            Route::get('/changes-policies', [ChangeController::class, 'policies'])->name('changes.policies');
            Route::put('/changes-policies/{policy}', [ChangeController::class, 'savePolicy'])->whereNumber('policy')->name('changes.policies.update');
        });

        Route::middleware('permission:releases.view')->group(function () {
            Route::get('/releases', [ReleaseController::class, 'index'])->name('releases.index');
            Route::get('/releases/calendar', [ReleaseController::class, 'calendar'])->name('releases.calendar');
            Route::get('/releases/documents/{document}', [ReleaseController::class, 'document'])->whereNumber('document')->name('releases.documents.show');
            Route::get('/releases/{release}', [ReleaseController::class, 'show'])->whereNumber('release')->name('releases.show');
        });
        Route::middleware('permission:releases.manage')->group(function () {
            Route::post('/releases', [ReleaseController::class, 'store'])->name('releases.store');
            Route::put('/releases/{release}', [ReleaseController::class, 'update'])->whereNumber('release')->name('releases.update');
            Route::post('/releases/{release}/changes', [ReleaseController::class, 'attach'])->whereNumber('release')->name('releases.attach');
            Route::delete('/releases/{release}/changes/{change}', [ReleaseController::class, 'detach'])->whereNumber(['release', 'change'])->name('releases.detach');
            Route::post('/releases/{release}/cases', [ReleaseController::class, 'addCase'])->whereNumber('release')->name('releases.cases.store');
            Route::post('/releases/{release}/transition', [ReleaseController::class, 'transition'])->whereNumber('release')->name('releases.transition');
            Route::post('/releases/{release}/reopen', [ReleaseController::class, 'reopen'])->whereNumber('release')->name('releases.reopen');
        });
        Route::middleware('permission:releases.test')->group(function () {
            Route::post('/releases/cases/{case}/run', [ReleaseController::class, 'runCase'])->whereNumber('case')->middleware('throttle:60,1')->name('releases.cases.run');
            Route::post('/releases/{release}/defects', [ReleaseController::class, 'defect'])->whereNumber('release')->name('releases.defects.store');
            Route::post('/releases/defects/{defect}/status', [ReleaseController::class, 'defectStatus'])->whereNumber('defect')->name('releases.defects.status');
        });
        Route::post('/releases/{release}/signoff', [ReleaseController::class, 'signoff'])->whereNumber('release')->middleware('permission:releases.signoff')->name('releases.signoff');
        Route::middleware('permission:releases.deploy')->group(function () {
            Route::post('/releases/{release}/approve', [ReleaseController::class, 'approve'])->whereNumber('release')->name('releases.approve');
            Route::post('/releases/{release}/deployed', [ReleaseController::class, 'deployed'])->whereNumber('release')->name('releases.deployed');
        });

        Route::middleware('permission:contracts.view')->group(function () {
            Route::get('/contracts', [ContractController::class, 'index'])->name('contracts.index');
            Route::get('/contracts/{contract}', [ContractController::class, 'show'])->whereNumber('contract')->name('contracts.show');
        });
        Route::middleware('permission:contracts.manage')->group(function () {
            Route::post('/contracts', [ContractController::class, 'store'])->name('contracts.store');
            Route::put('/contracts/{contract}', [ContractController::class, 'update'])->whereNumber('contract')->name('contracts.update');
            Route::put('/contracts/{contract}/levels', [ContractController::class, 'levels'])->whereNumber('contract')->name('contracts.levels');
            Route::post('/contracts/{contract}/activate', [ContractController::class, 'activate'])->whereNumber('contract')->name('contracts.activate');
            Route::post('/contracts/{contract}/terminate', [ContractController::class, 'terminate'])->whereNumber('contract')->name('contracts.terminate');
        });

        Route::middleware('permission:timesheets.submit')->group(function () {
            Route::get('/timesheets', [TimesheetController::class, 'mine'])->name('timesheets.index');
            Route::post('/timesheets/{sheet}/entries', [TimesheetController::class, 'addEntry'])->whereNumber('sheet')->name('timesheets.entries.store');
            Route::delete('/timesheets/{sheet}/entries/{entry}', [TimesheetController::class, 'removeEntry'])->whereNumber(['sheet', 'entry'])->name('timesheets.entries.destroy');
            Route::post('/timesheets/{sheet}/submit', [TimesheetController::class, 'submit'])->whereNumber('sheet')->name('timesheets.submit');
        });
        Route::middleware('permission:timesheets.view')->group(function () {
            Route::get('/timesheets/team', [TimesheetController::class, 'team'])->name('timesheets.team');
            Route::get('/timesheets/{sheet}', [TimesheetController::class, 'show'])->whereNumber('sheet')->name('timesheets.show');
        });
        Route::middleware('permission:timesheets.approve')->group(function () {
            Route::get('/timesheets/approvals', [TimesheetController::class, 'approvals'])->name('timesheets.approvals');
            Route::post('/timesheets/{sheet}/decide', [TimesheetController::class, 'decide'])->whereNumber('sheet')->name('timesheets.decide');
        });
        Route::get('/timesheets-export', [TimesheetController::class, 'export'])->middleware('permission:timesheets.export')->name('timesheets.export');

        Route::middleware('permission:reviews.view')->group(function () {
            Route::get('/reviews', [ReviewController::class, 'index'])->name('reviews.index');
            Route::get('/reviews/{review}', [ReviewController::class, 'show'])->whereNumber('review')->name('reviews.show');
            Route::get('/reviews/{review}/export', [ReviewController::class, 'export'])->whereNumber('review')->name('reviews.export');
        });
        Route::middleware('permission:reviews.generate')->group(function () {
            Route::post('/reviews', [ReviewController::class, 'store'])->name('reviews.store');
            Route::put('/reviews/{review}', [ReviewController::class, 'update'])->whereNumber('review')->name('reviews.update');
        });
        Route::post('/reviews/{review}/signoff', [ReviewController::class, 'signoff'])->whereNumber('review')->middleware('permission:reviews.signoff')->name('reviews.signoff');

        // Reports and dashboards (P8). Opening them is `reports.view`; what a report shows is decided by the permission and scope of the data behind it (a report the person may not run is a
        // 404). Saving, sharing and scheduling are `reports.build`; the exports are `reports.export` (and the module's own export right, checked in the controller). Reports are
        // named only by their catalogue key.
        Route::middleware('permission:reports.view')->group(function () {
            Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
            Route::get('/reports/saved/{saved}', [ReportController::class, 'saved'])->whereNumber('saved')->name('reports.saved');
            Route::get('/reports/{report}', [ReportController::class, 'show'])->where('report', '[a-z_]+')->name('reports.show');
            Route::get('/reports/{report}/print', [ReportController::class, 'print'])->where('report', '[a-z_]+')->name('reports.print');
            Route::get('/dashboards', [ReportDashboardController::class, 'index'])->name('dashboards.index');
            Route::get('/dashboards/{dashboard}', [ReportDashboardController::class, 'show'])->where('dashboard', '[a-z-]+')->name('dashboards.show');
        });
        Route::middleware('permission:reports.build')->group(function () {
            Route::post('/reports/{report}/saved', [SavedReportController::class, 'store'])->where('report', '[a-z_]+')->name('reports.save');
            Route::post('/reports/saved/{saved}/share', [SavedReportController::class, 'share'])->whereNumber('saved')->name('reports.share');
            Route::delete('/reports/saved/{saved}', [SavedReportController::class, 'destroy'])->whereNumber('saved')->name('reports.forget');
            Route::post('/reports/saved/{saved}/schedule', [SavedReportController::class, 'schedule'])->whereNumber('saved')->name('reports.schedule');
            Route::delete('/reports/saved/{saved}/schedule', [SavedReportController::class, 'unschedule'])->whereNumber('saved')->name('reports.unschedule');
        });
        Route::get('/reports/{report}/export', [ReportController::class, 'export'])->where('report', '[a-z_]+')->middleware('permission:reports.export')->name('reports.export');

        // P9: maintenance, operations, security. Every route names the permission its door needs, like the rest of the register.
        Route::middleware('permission:maintenance.view')->group(function () {
            Route::get('/maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
            Route::get('/maintenance/{order}', [MaintenanceController::class, 'show'])->whereNumber('order')->name('maintenance.show');
        });
        Route::middleware('permission:maintenance.manage')->group(function () {
            Route::post('/maintenance/plans', [MaintenanceController::class, 'storePlan'])->name('maintenance.plans.store');
            Route::post('/maintenance/plans/{plan}/toggle', [MaintenanceController::class, 'togglePlan'])->whereNumber('plan')->name('maintenance.plans.toggle');
            Route::post('/maintenance', [MaintenanceController::class, 'store'])->name('maintenance.store');
            Route::post('/maintenance/{order}/assign', [MaintenanceController::class, 'assign'])->whereNumber('order')->name('maintenance.assign');
            Route::post('/maintenance/{order}/cancel', [MaintenanceController::class, 'cancel'])->whereNumber('order')->name('maintenance.cancel');
        });
        Route::middleware('permission:maintenance.work')->group(function () {
            Route::post('/maintenance/{order}/start', [MaintenanceController::class, 'start'])->whereNumber('order')->name('maintenance.start');
            Route::post('/maintenance/{order}/complete', [MaintenanceController::class, 'complete'])->whereNumber('order')->name('maintenance.complete');
        });
        Route::middleware('permission:operations.view')->group(function () {
            Route::get('/operations', [OperationsController::class, 'index'])->name('operations.index');
            Route::get('/operations/availability', [OperationsController::class, 'availability'])->name('operations.availability');
            Route::get('/operations/storage', [OperationsController::class, 'storage'])->name('operations.storage');
            Route::get('/operations/capacity', [OperationsController::class, 'capacity'])->name('operations.capacity');
            Route::get('/operations/backups', [OperationsController::class, 'backups'])->name('operations.backups');
            Route::get('/operations/notifications', [NotificationAdminController::class, 'index'])->name('operations.notifications');
        });
        Route::middleware('permission:operations.manage')->group(function () {
            Route::post('/operations/availability/outages', [OperationsController::class, 'storeOutage'])->name('operations.outages.store');
            Route::post('/operations/availability/outages/{outage}/close', [OperationsController::class, 'closeOutage'])->whereNumber('outage')->name('operations.outages.close');
            Route::put('/operations/storage/quota', [OperationsController::class, 'saveQuota'])->name('operations.storage.quota');
            Route::put('/operations/storage/retention', [OperationsController::class, 'saveRetention'])->name('operations.storage.retention');
            Route::put('/operations/notifications', [NotificationAdminController::class, 'save'])->name('operations.notifications.save');
            Route::get('/operations/settings', [OperationsController::class, 'settings'])->name('operations.settings');
            Route::put('/operations/settings', [OperationsController::class, 'saveSettings'])->name('operations.settings.save');
        });
        Route::middleware('permission:backups.manage')->group(function () {
            Route::post('/operations/backups', [OperationsController::class, 'takeBackup'])->name('operations.backups.take');
            Route::post('/operations/backups/test', [OperationsController::class, 'testBackup'])->name('operations.backups.test');
        });
        Route::get('/operations/security', [SecurityController::class, 'index'])->middleware('permission:security.view')->name('operations.security');
        Route::post('/operations/security/sessions/{session}/end', [SecurityController::class, 'end'])->middleware('permission:security.manage')->where('session', '[A-Za-z0-9]{20,64}')->name('operations.security.end');

        // P10: search, documents and automation. Search and the library are open to anyone with a role; what they return is cut down by the policy of each thing.
        Route::get('/search', [SearchController::class, 'index'])->middleware('permission:search.use')->name('search.index');
        Route::middleware('permission:documents.view')->group(function () {
            Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
            Route::get('/documents/{document}', [DocumentController::class, 'show'])->whereNumber('document')->name('documents.show');
            // The file itself: only through the signed link the page makes (ten minutes), and the policy is checked again.
            Route::get('/documents/{document}/file', [DocumentController::class, 'file'])->whereNumber('document')->middleware('signed')->name('documents.file');
        });
        Route::middleware('permission:documents.upload')->group(function () {
            Route::post('/documents', [DocumentController::class, 'store'])->middleware('throttle:30,1')->name('documents.store');
            Route::post('/documents/{document}/versions', [DocumentController::class, 'version'])->whereNumber('document')->middleware('throttle:30,1')->name('documents.version');
        });
        Route::post('/documents/{document}/remove', [DocumentController::class, 'remove'])->whereNumber('document')->middleware('permission:documents.manage')->name('documents.remove');
        Route::get('/automation', [AutomationController::class, 'index'])->middleware('permission:automation.view')->name('automation.index');
        Route::middleware('permission:automation.manage')->group(function () {
            Route::post('/automation/install', [AutomationController::class, 'install'])->name('automation.install');
            Route::put('/automation/{rule}', [AutomationController::class, 'update'])->whereNumber('rule')->name('automation.update');
            Route::post('/automation/{rule}/dry-run', [AutomationController::class, 'dryRun'])->whereNumber('rule')->middleware('throttle:20,1')->name('automation.dry-run');
        });

        // P11: integration. The API documentation and tokens, webhooks and scheduled import sources. Viewing is for anyone who may; setting up is the administrator's.
        Route::middleware('permission:integrations.view')->get('/integrations/api', [IntegrationsController::class, 'api'])->name('integrations.api');
        Route::middleware('permission:integrations.view,organisation')->group(function () {
            Route::get('/integrations', [IntegrationsController::class, 'index'])->name('integrations.index');
            Route::get('/integrations/webhooks', [WebhookController::class, 'index'])->name('webhooks.index');
            Route::get('/integrations/webhooks/{webhook}', [WebhookController::class, 'show'])->whereNumber('webhook')->name('webhooks.show');
            Route::get('/integrations/sources', [ImportSourceController::class, 'index'])->name('sources.index');
            Route::get('/integrations/sources/{source}', [ImportSourceController::class, 'show'])->whereNumber('source')->name('sources.show');
        });
        Route::middleware('permission:integrations.tokens')->group(function () {
            Route::post('/integrations/tokens', [IntegrationsController::class, 'store'])->middleware('throttle:10,1')->name('integrations.tokens.store');
            Route::delete('/integrations/tokens/{token}', [IntegrationsController::class, 'destroy'])->whereNumber('token')->name('integrations.tokens.destroy');
        });
        Route::middleware('permission:integrations.manage')->group(function () {
            Route::post('/integrations/webhooks', [WebhookController::class, 'store'])->middleware('throttle:20,1')->name('webhooks.store');
            Route::put('/integrations/webhooks/{webhook}', [WebhookController::class, 'update'])->whereNumber('webhook')->name('webhooks.update');
            Route::post('/integrations/webhooks/{webhook}/ping', [WebhookController::class, 'ping'])->whereNumber('webhook')->middleware('throttle:10,1')->name('webhooks.ping');
            Route::post('/integrations/webhooks/{webhook}/activate', [WebhookController::class, 'activate'])->whereNumber('webhook')->name('webhooks.activate');
            Route::post('/integrations/webhooks/{webhook}/deactivate', [WebhookController::class, 'deactivate'])->whereNumber('webhook')->name('webhooks.deactivate');
            Route::post('/integrations/webhooks/{webhook}/rotate', [WebhookController::class, 'rotate'])->whereNumber('webhook')->name('webhooks.rotate');
            Route::delete('/integrations/webhooks/{webhook}', [WebhookController::class, 'destroy'])->whereNumber('webhook')->name('webhooks.destroy');
            Route::post('/integrations/sources', [ImportSourceController::class, 'store'])->middleware('throttle:20,1')->name('sources.store');
            Route::put('/integrations/sources/{source}', [ImportSourceController::class, 'update'])->whereNumber('source')->name('sources.update');
            Route::post('/integrations/sources/{source}/run', [ImportSourceController::class, 'run'])->whereNumber('source')->middleware('throttle:6,1')->name('sources.run');
            Route::post('/integrations/sources/{source}/activate', [ImportSourceController::class, 'activate'])->whereNumber('source')->name('sources.activate');
            Route::post('/integrations/sources/{source}/deactivate', [ImportSourceController::class, 'deactivate'])->whereNumber('source')->name('sources.deactivate');
            Route::delete('/integrations/sources/{source}', [ImportSourceController::class, 'destroy'])->whereNumber('source')->name('sources.destroy');
        });

        Route::middleware('permission:audit.view')->get('/audit', [AuditController::class, 'index'])->name('audit.index');
        Route::get('/audit-export', [AuditController::class, 'export'])->middleware('permission:audit.export')->name('audit.export');
        Route::post('/audit/verify', [AuditController::class, 'verify'])->middleware('permission:audit.verify')->name('audit.verify');
    });
});

// Local-only sign-in for design and audit sessions (the accessibility sweep uses it). Registered only in the 'local' and 'testing' environments, so it does not exist in production:
// the route is absent, not guarded; and only when ASSETS_DEV_ROUTES=true as well (config app.dev_routes, default false), a second switch.
if (app()->environment('local', 'testing') && config('app.dev_routes')) {
    Route::get('/dev/login/{user}', function (Request $request, string $user) {
        $account = User::query()
            ->when(ctype_digit($user), fn ($q) => $q->where('id', (int) $user), fn ($q) => $q->where('email', $user))
            ->firstOrFail();

        // Switching person: drop the previous person's session data first, or Jetstream's session guard sees a different password hash and signs the new person out again.
        $request->session()->flush();
        auth()->login($account);
        $request->session()->regenerate();

        $to = (string) $request->query('to', '/dashboard');

        return redirect(str_starts_with($to, '/') && ! str_starts_with($to, '//') ? $to : '/dashboard');
    })->name('dev.login');
}

// Every address no route answers lands here and gets a 404 (or a 405 when another method would have been answered), inside the web group so the page can read the session.
Route::fallback(NotFoundController::class);
