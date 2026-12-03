<?php

use App\Http\Controllers\Auth\EcosystemAuthController;
use App\Http\Controllers\Auth\SignInEntryController;
use App\Http\Controllers\Condition\ConditionController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Disposal\DisposalController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Movement\MovementController;
use App\Http\Controllers\NotFoundController;
use App\Http\Controllers\ReadyController;
use App\Http\Controllers\Reconciliation\ExceptionController;
use App\Http\Controllers\Reconciliation\RulesController;
use App\Http\Controllers\Reconciliation\RunController;
use App\Http\Controllers\Register\AccessController;
use App\Http\Controllers\Register\ApprovalController;
use App\Http\Controllers\Register\AssetController;
use App\Http\Controllers\Register\AssetStateController;
use App\Http\Controllers\Register\AuditController;
use App\Http\Controllers\Register\DataQualityController;
use App\Http\Controllers\Register\ImportController;
use App\Http\Controllers\Register\StructureController;
use App\Http\Controllers\Support\CallController;
use App\Http\Controllers\Support\IncidentController;
use App\Http\Controllers\Support\MonitorController;
use App\Http\Controllers\Support\ProblemController;
use App\Http\Controllers\Support\SettingsController;
use App\Http\Controllers\Verification\DiscrepancyController;
use App\Http\Controllers\Verification\ProjectController;
use App\Http\Controllers\Verification\StationController;
use App\Http\Middleware\EnsureCompanyEntitled;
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
    EnsureCompanyEntitled::class,
])->group(function () {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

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
