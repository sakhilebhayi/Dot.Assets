<?php

namespace Tests\Support;

use App\Enums\AssetCondition;
use App\Enums\ChangeType;
use App\Enums\DisposalMethod;
use App\Enums\ImportKind;
use App\Enums\ReleaseStatus;
use App\Enums\Role;
use App\Enums\TimesheetActivity;
use App\Enums\UatResult;
use App\Models\AssetCategory;
use App\Models\CostCentre;
use App\Models\Custodian;
use App\Models\Department;
use App\Models\ImportSource;
use App\Models\Location;
use App\Models\ReconciliationException;
use App\Models\RegisterDocument;
use App\Models\RoleAssignment;
use App\Models\SavedReport;
use App\Models\Team;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Services\Access\OrganisationBootstrap;
use App\Services\Automation\Automation;
use App\Services\Condition\Conditions;
use App\Services\Disposal\Disposals;
use App\Services\Documents\Documents;
use App\Services\Governance\ChangeRequests;
use App\Services\Governance\Contracts;
use App\Services\Governance\QuarterlyReviews;
use App\Services\Governance\Releases;
use App\Services\Governance\Timesheets;
use App\Services\Import\ImportRunner;
use App\Services\Maintenance\Maintenance;
use App\Services\Media\RegisterDocuments;
use App\Services\Movement\Movements;
use App\Services\Reconciliation\ReconciliationRuns;
use App\Services\Register\ApprovalWorkflow;
use App\Services\Register\AssetChanges;
use App\Services\Support\Incidents;
use App\Services\Support\Problems;
use App\Services\Support\SupportCalls;
use App\Services\Verification\VerificationProjects;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;

/**
 * The signed-in smoke check: open every page as the person who is meant to see it and compare the answer with the one expected. Used two ways:
 *
 *   - Tests\Feature\Audit\SignedInSmokeTest runs it in the normal suite (routes as the suite has them);
 *   - tests/Support/signed-in-smoke.sh runs it with `route:cache`, `config:cache` and `event:cache` all active, which is how production
 *     runs (tests/Support/signed-in-smoke.php drives it).
 *
 * pages() lists what is opened; uncoveredRoutes() lists authenticated GET routes that are neither opened nor deliberately skipped,
 * so a new page cannot be forgotten.
 */
final class SignedInSmoke
{
    /** Authenticated GET routes that are deliberately not opened, and why. */
    private const SKIPPED = [
        'assets/new/from-finance/{uuid}' => 'off unless ASSETS_FROM_FINANCE_ENABLED, and asks Dot.Finance; covered by AssetFromFinanceTest',
        'sso/claim' => 'needs a claim in the session',
        'user/confirm-password' => 'Fortify password confirmation; covered by PasswordConfirmationTest',
        'user/confirmed-password-status' => 'Fortify JSON endpoint; covered by PasswordConfirmationTest',
        'user/two-factor-qr-code' => 'needs two-factor enabled; covered by TwoFactorAuthenticationSettingsTest',
        'user/two-factor-secret-key' => 'needs two-factor enabled; covered by TwoFactorAuthenticationSettingsTest',
        'user/two-factor-recovery-codes' => 'needs two-factor enabled; covered by TwoFactorAuthenticationSettingsTest',
        'teams/{team}' => 'needs a team id; covered by UpdateTeamNameTest and the team tests',
        'team-invitations/{invitation}' => 'a signed link; covered by InviteTeamMemberTest',
        'structure/{kind}' => 'the kind is a fixed list; opened below as /structure/departments',
        'structure/{kind}/new' => 'opened below as /structure/departments/new',
        'structure/{kind}/{id}/edit' => 'opened below as /structure/departments/{id}/edit',
        'verification/photos/{photo}' => 'a signed, short-lived address; covered by the verification photo tests',
        'conditions/photos/{photo}' => 'a photograph of an assessment; covered by the condition photo tests',
        'documents/{document}/file' => 'a signed, short-lived address; covered by DocumentLibraryTest',
        'imports/template/{kind}' => 'the kind is a fixed list; opened below as /imports/template/asset_register',
    ];

    /** @var array<string, int> ids of the seeded register rows */
    private array $ids = [];

    /** @var list<int> */
    private array $created = [];

    /** @return array<string, User> */
    public function seed(): array
    {
        $member = User::factory()->withPersonalTeam()->create(['name' => 'Smoke Member', 'email' => 'smoke-member-'.uniqid().'@example.test']);
        $member->forceFill(['email_verified_at' => now()])->save();
        $this->created[] = $member->id;

        // A company with its owner (System Administrator on first visit), a colleague with a role to approve, a colleague with none, and a small register.
        $owner = $this->person('Smoke Owner');
        $team = Team::query()->forceCreate(['user_id' => $owner->id, 'name' => 'Smoke Company', 'personal_team' => false, 'infodot_team_uuid' => '00000000-0000-4000-8000-000000000001']);
        $owner->switchTeam($team);
        $approver = $this->person('Smoke Approver');
        $norole = $this->person('Smoke Newcomer');

        foreach ([$approver, $norole] as $colleague) {
            $team->users()->attach($colleague, ['role' => 'editor']);
            $colleague->switchTeam($team);
        }

        app(OrganisationBootstrap::class)->ensureOwnerIsAdministrator($owner, $team);

        CurrentOrganisation::run((int) $team->id, function () use ($owner, $approver): void {
            RoleAssignment::query()->create(['user_id' => $approver->id, 'role' => Role::AssetManager]);
            $department = Department::query()->create(['code' => 'OPS', 'name' => 'Operations']);
            $cost = CostCentre::query()->create(['code' => 'C100', 'name' => 'Operations centre', 'department_id' => $department->id]);
            $location = Location::query()->create(['code' => 'HQ', 'name' => 'Head office', 'depth' => 0]);
            $category = AssetCategory::query()->create(['code' => 'IT', 'name' => 'IT equipment']);
            Custodian::query()->create(['name' => 'Sam Keeper', 'department_id' => $department->id]);

            $asset = app(AssetChanges::class)->create($owner, [
                'description' => 'Smoke laptop', 'category_id' => $category->id, 'department_id' => $department->id, 'cost_centre_id' => $cost->id, 'location_id' => $location->id,
                'acquisition_cost_cents' => 1500000, 'current_value_cents' => 1200000,
            ]);
            app(ApprovalWorkflow::class)->decide($approver, $asset->approvals()->firstOrFail(), true, 'Smoke check');

            // P10: a document on the asset (with a second version). It is made first, so it is the first row of the documents table and the accessibility sweep can open /documents/2.
            $libraryPdf = tempnam(sys_get_temp_dir(), 'lib').'.pdf';
            file_put_contents($libraryPdf, "%PDF-1.4\nlibrary one\n%%EOF");
            $libraryDoc = app(Documents::class)->attach($owner, 'asset', $asset, new UploadedFile($libraryPdf, 'warranty.pdf', 'application/pdf', null, true), 'Smoke warranty', 'certificate');
            file_put_contents($libraryPdf, "%PDF-1.4\nlibrary two\n%%EOF");
            $libraryDoc = app(Documents::class)->newVersion($owner, $libraryDoc, new UploadedFile($libraryPdf, 'warranty.pdf', 'application/pdf', null, true), 'Renewed');
            @unlink($libraryPdf);
            // One checked import, so its pages (report, mapping, status) have something to show.
            $csv = tempnam(sys_get_temp_dir(), 'smoke').'.csv';
            file_put_contents($csv, "Asset number,Description,Acquisition cost\nSMK-1,Smoke chair,1200\nSMK-2,Smoke desk,bad\n");
            $runner = app(ImportRunner::class);
            $batch = $runner->upload($owner, new UploadedFile($csv, 'smoke.csv', 'text/csv', null, true), ImportKind::AssetRegister);
            $batch = $runner->saveMapping($owner, $batch, ['asset_number' => 'Asset number', 'description' => 'Description', 'acquisition_cost' => 'Acquisition cost'], []);
            $runner->validate($batch);
            @unlink($csv);

            // One running verification project (the owner verifies), so the station, the manifest and the report have something to show.
            $projects = app(VerificationProjects::class);
            $verification = $projects->create($owner, ['name' => 'Smoke count', 'period_start' => now()->toDateString(), 'period_end' => now()->addDays(7)->toDateString()]);
            $projects->setVerifiers($owner, $verification, [(int) $owner->id]);
            $projects->activate($owner, $verification);

            // One approved financial register and one finished reconciliation run over it, so the run, its cases and its downloads have something to show.
            $fin = tempnam(sys_get_temp_dir(), 'smokefin').'.csv';
            file_put_contents($fin, "Asset number,Cost\nSMK-9,1000\n");
            $financial = $runner->upload($owner, new UploadedFile($fin, 'finance.csv', 'text/csv', null, true), ImportKind::FinancialRegister);
            $financial = $runner->saveMapping($owner, $financial, ['asset_number' => 'Asset number', 'cost' => 'Cost'], ['as_at' => now()->subDay()->toDateString()]);
            $runner->validate($financial);
            $runner->submit($owner, $financial->refresh());
            $runner->decide($approver, $financial->refresh(), true);
            $run = app(ReconciliationRuns::class)->start($owner, []);
            app(ReconciliationRuns::class)->execute((int) $run->id);
            $reconCase = ReconciliationException::query()->where('run_id', $run->id)->orderBy('id')->first();

            // One movement waiting for approval and one disposal waiting for approval (of a second asset that is in service), each with a document, and one assessment, so P5's pages have something to show.
            $second = app(AssetChanges::class)->create($owner, [
                'description' => 'Smoke projector', 'category_id' => $category->id, 'department_id' => $department->id, 'cost_centre_id' => $cost->id, 'location_id' => $location->id,
                'acquisition_cost_cents' => 800000, 'current_value_cents' => 500000, 'lifecycle' => 'in_service',
            ]);
            app(ApprovalWorkflow::class)->decide($approver, $second->approvals()->firstOrFail(), true, 'Smoke check');
            $room = Location::query()->create(['code' => 'ST', 'name' => 'Store room', 'depth' => 0]);
            $movement = app(Movements::class)->request($owner, [(int) $asset->id], ['location_id' => (int) $room->id], 'Smoke move', now()->toDateString());
            $pdf = tempnam(sys_get_temp_dir(), 'smokedoc').'.pdf';
            file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
            $movementDoc = app(RegisterDocuments::class)->store($owner, 'movement', $movement, new UploadedFile($pdf, 'waybill.pdf', 'application/pdf', null, true));
            $disposal = app(Disposals::class)->request($owner, $second, DisposalMethod::Scrap, 'Smoke scrap', now()->toDateString());
            $disposalDoc = app(RegisterDocuments::class)->store($owner, 'disposal', $disposal, new UploadedFile($pdf, 'quote.pdf', 'application/pdf', null, true));
            app(Conditions::class)->assess($owner, $asset, AssetCondition::Fair, 'Smoke look');

            // One support call with a document, one major incident and one problem about it, so the support pages have something to show.
            $supportCall = app(SupportCalls::class)->create($owner, ['kind' => 'incident', 'category' => 'hardware', 'title' => 'Smoke printer jam', 'description' => 'The smoke printer is jammed.', 'impact' => 2, 'urgency' => 2, 'asset_ids' => [(int) $asset->id]]);
            $supportDoc = app(RegisterDocuments::class)->store($owner, 'support_call', $supportCall, new UploadedFile($pdf, 'photo.pdf', 'application/pdf', null, true));
            $incident = app(Incidents::class)->declare($owner, 'Smoke outage', 2, 'Smoke summary', null, [(int) $supportCall->id]);
            app(Incidents::class)->update($incident, $owner, 'stakeholders', 'Smoke update.');
            $problem = app(Problems::class)->create($owner, 'Smoke problem', 'Smoke statement', null, [(int) $supportCall->id]);

            // One change, one release with a test run and its evidence, one contract, one timesheet week and one (draft) quarterly review, so the governance pages have something to show.
            $change = app(ChangeRequests::class)->create($owner, ['title' => 'Smoke change', 'description' => 'Replace the smoke printer.', 'type' => ChangeType::Normal, 'risk' => 2, 'impact' => 2], [(int) $asset->id]);
            $release = app(Releases::class)->create($owner, 'Smoke release', '1.0', 'Smoke release notes.', now()->addWeek()->toDateString());
            $case = app(Releases::class)->addCase($release, $owner, 'Smoke test', 'Open the page.', 'It opens.', true, null);
            app(Releases::class)->transition($release, $owner, ReleaseStatus::InUat);
            app(Releases::class)->run($case, $owner, UatResult::Pass, 'Smoke pass', new UploadedFile($pdf, 'evidence.pdf', 'application/pdf', null, true));
            $releaseDoc = RegisterDocument::query()->where('subject_type', 'uat_execution')->latest('id')->first();
            $contract = app(Contracts::class)->create($owner, ['vendor' => 'Smoke Supplier', 'title' => 'Smoke support contract', 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->addYear()->toDateString(), 'renewal_notice_days' => 60, 'monthly_fee' => '1000']);
            $sheet = app(Timesheets::class)->forWeek($owner, CarbonImmutable::now());
            app(Timesheets::class)->addEntry($sheet, $owner, CarbonImmutable::now()->toDateString(), 90, TimesheetActivity::Support, (int) $contract->id, null, 'Smoke time');
            $review = app(QuarterlyReviews::class)->generate($owner, (int) now()->startOfQuarter()->subQuarter()->year, (int) now()->startOfQuarter()->subQuarter()->quarter);

            @unlink($pdf);

            $savedReport = SavedReport::query()->create(['user_id' => $owner->id, 'name' => 'Smoke report', 'report_key' => 'assets', 'spec' => ['columns' => ['asset_number', 'description'], 'sort' => 'asset_number', 'direction' => 'asc'], 'shared' => true]);

            $workOrder = app(Maintenance::class)->raise($owner, ['asset_id' => $asset->id, 'title' => 'Smoke inspection', 'due_on' => now()->addDays(3)->toDateString()]);

            // P10: the automation rules, all off.
            app(Automation::class)->install($owner);

            // P11: one webhook (off) and one import source (off), so the integration pages have something to show. Neither is ever run here.
            $webhook = WebhookEndpoint::query()->create(['name' => 'Smoke webhook', 'url' => 'https://hooks.example.com/smoke', 'secret' => 'whsec_smoke', 'events' => ['asset.created'], 'active' => false, 'created_by' => $owner->id]);
            $source = ImportSource::query()->create(['name' => 'Smoke source', 'driver' => 'https', 'kind' => 'asset_register', 'url' => 'https://erp.example.com/smoke.csv', 'frequency' => 'daily', 'active' => false, 'created_by' => $owner->id]);

            $this->ids = [
                'webhook' => (int) $webhook->id, 'source' => (int) $source->id,
                'document' => (int) $libraryDoc->id, 'work_order' => (int) $workOrder->id, 'saved_report' => (int) $savedReport->id,
                'change' => (int) $change->id, 'release' => (int) $release->id, 'release_doc' => (int) ($releaseDoc->id ?? 1), 'contract' => (int) $contract->id, 'sheet' => (int) $sheet->id, 'review' => (int) $review->id,
                'support_call' => (int) $supportCall->id, 'support_doc' => (int) $supportDoc->id, 'incident' => (int) $incident->id, 'problem' => (int) $problem->id,
                'asset' => (int) $asset->id, 'department' => (int) $department->id, 'batch' => (int) $batch->id, 'project' => (int) $verification->id, 'run' => (int) $run->id, 'case' => (int) ($reconCase->id ?? 1),
                'movement' => (int) $movement->id, 'movement_doc' => (int) $movementDoc->id, 'disposal' => (int) $disposal->id, 'disposal_doc' => (int) $disposalDoc->id,
            ];
        });

        return ['member' => $member->fresh(), 'admin' => $owner->fresh(), 'norole' => $norole->fresh()];
    }

    private function person(string $name): User
    {
        $user = User::factory()->withPersonalTeam()->create(['name' => $name, 'email' => 'smoke-'.uniqid().'@example.test']);
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->created[] = $user->id;

        return $user;
    }

    public function forget(): void
    {
        if ($this->created !== []) {
            User::query()->whereIn('id', $this->created)->each(function (User $user): void {
                try {
                    $user->teams()->detach();
                    $user->ownedTeams()->delete();
                    $user->delete();
                } catch (\Throwable) {
                    // A person with register or audit history cannot be deleted, by design (foreign keys are RESTRICT). The throwaway database is dropped by the caller.
                }
            });
        }

        $this->created = [];
    }

    /** @return list<array{who: string, uri: string, expect?: int}> */
    public function pages(): array
    {
        return [
            ['who' => 'guest', 'uri' => '/'],
            ['who' => 'guest', 'uri' => '/up'],
            ['who' => 'guest', 'uri' => '/ready'],
            ['who' => 'guest', 'uri' => '/login'],
            ['who' => 'guest', 'uri' => '/forgot-password'],
            ['who' => 'guest', 'uri' => '/cookies'],
            ['who' => 'guest', 'uri' => '/terms-of-service'],
            ['who' => 'guest', 'uri' => '/privacy-policy'],
            ['who' => 'guest', 'uri' => '/no-such-page', 'expect' => 404],
            ['who' => 'guest', 'uri' => '/dashboard', 'expect' => 302],
            ['who' => 'member', 'uri' => '/dashboard'],
            ['who' => 'member', 'uri' => '/user/profile'],
            ['who' => 'member', 'uri' => '/teams/create', 'expect' => 403], // companies come from InfoDot; nobody makes one here (EA round 2)
            ['who' => 'member', 'uri' => '/', 'expect' => 302],
            ['who' => 'member', 'uri' => '/assets', 'expect' => 403],
            ['who' => 'member', 'uri' => '/imports', 'expect' => 403],

            // The register, as the company's administrator; and as someone in the company who holds no role (sees nothing).
            ['who' => 'admin', 'uri' => '/dashboard'],
            ['who' => 'admin', 'uri' => '/assets'],
            ['who' => 'admin', 'uri' => '/assets?q=laptop&lifecycle=planned&archived=0'],
            ['who' => 'admin', 'uri' => '/assets/'.($this->ids['asset'] ?? 1)],
            ['who' => 'admin', 'uri' => '/assets/new'],
            ['who' => 'admin', 'uri' => '/assets/'.($this->ids['asset'] ?? 1).'/edit'],
            ['who' => 'admin', 'uri' => '/assets-export'],
            ['who' => 'admin', 'uri' => '/approvals'],
            ['who' => 'admin', 'uri' => '/structure', 'expect' => 302],
            ['who' => 'admin', 'uri' => '/structure/departments'],
            ['who' => 'admin', 'uri' => '/structure/cost-centres'],
            ['who' => 'admin', 'uri' => '/structure/locations'],
            ['who' => 'admin', 'uri' => '/structure/categories'],
            ['who' => 'admin', 'uri' => '/structure/custodians'],
            ['who' => 'admin', 'uri' => '/structure/departments/new'],
            ['who' => 'admin', 'uri' => '/structure/departments/'.($this->ids['department'] ?? 1).'/edit'],
            ['who' => 'admin', 'uri' => '/structure/nonsense', 'expect' => 404],
            ['who' => 'admin', 'uri' => '/access'],
            ['who' => 'admin', 'uri' => '/audit'],
            ['who' => 'admin', 'uri' => '/audit-export'],
            ['who' => 'admin', 'uri' => '/imports'],
            ['who' => 'admin', 'uri' => '/imports/new'],
            ['who' => 'admin', 'uri' => '/imports/template/asset_register'],
            ['who' => 'admin', 'uri' => '/imports/template/nonsense', 'expect' => 404],
            ['who' => 'admin', 'uri' => '/imports/'.($this->ids['batch'] ?? 1)],
            ['who' => 'admin', 'uri' => '/imports/'.($this->ids['batch'] ?? 1).'/mapping'],
            ['who' => 'admin', 'uri' => '/imports/'.($this->ids['batch'] ?? 1).'/status'],
            ['who' => 'admin', 'uri' => '/imports/'.($this->ids['batch'] ?? 1).'/report'],
            ['who' => 'admin', 'uri' => '/quality'],
            ['who' => 'admin', 'uri' => '/verification'],
            ['who' => 'admin', 'uri' => '/verification/new'],
            ['who' => 'admin', 'uri' => '/verification/'.($this->ids['project'] ?? 1)],
            ['who' => 'admin', 'uri' => '/verification/'.($this->ids['project'] ?? 1).'/edit', 'expect' => 302],
            ['who' => 'admin', 'uri' => '/verification/'.($this->ids['project'] ?? 1).'/station'],
            ['who' => 'admin', 'uri' => '/verification/'.($this->ids['project'] ?? 1).'/manifest'],
            ['who' => 'admin', 'uri' => '/verification/'.($this->ids['project'] ?? 1).'/report'],
            ['who' => 'admin', 'uri' => '/verification/'.($this->ids['project'] ?? 1).'/report.csv'],
            ['who' => 'admin', 'uri' => '/reconciliation'],
            ['who' => 'admin', 'uri' => '/reconciliation/runs/'.($this->ids['run'] ?? 1)],
            ['who' => 'admin', 'uri' => '/reconciliation/runs/'.($this->ids['run'] ?? 1).'?tab=rollforward'],
            ['who' => 'admin', 'uri' => '/reconciliation/runs/'.($this->ids['run'] ?? 1).'?tab=additions'],
            ['who' => 'admin', 'uri' => '/reconciliation/runs/'.($this->ids['run'] ?? 1).'/status'],
            ['who' => 'admin', 'uri' => '/reconciliation/runs/'.($this->ids['run'] ?? 1).'/export'],
            ['who' => 'admin', 'uri' => '/reconciliation/cases/'.($this->ids['case'] ?? 1)],
            ['who' => 'admin', 'uri' => '/reconciliation-rules'],
            ['who' => 'admin', 'uri' => '/movements'],
            ['who' => 'admin', 'uri' => '/movements?status=requested&q=smoke'],
            ['who' => 'admin', 'uri' => '/movements/new'],
            ['who' => 'admin', 'uri' => '/movements/'.($this->ids['movement'] ?? 1)],
            ['who' => 'admin', 'uri' => '/movements/documents/'.($this->ids['movement_doc'] ?? 1)],
            ['who' => 'admin', 'uri' => '/movements-export'],
            ['who' => 'admin', 'uri' => '/conditions'],
            ['who' => 'admin', 'uri' => '/conditions?view=deteriorated'],
            ['who' => 'admin', 'uri' => '/conditions?view=recent'],
            ['who' => 'admin', 'uri' => '/conditions/assets/'.($this->ids['asset'] ?? 1)],
            ['who' => 'admin', 'uri' => '/conditions-settings'],
            ['who' => 'admin', 'uri' => '/disposals'],
            ['who' => 'admin', 'uri' => '/disposals?status=requested&method=scrap'],
            ['who' => 'admin', 'uri' => '/disposals/new'],
            ['who' => 'admin', 'uri' => '/disposals/'.($this->ids['disposal'] ?? 1)],
            ['who' => 'admin', 'uri' => '/disposals/documents/'.($this->ids['disposal_doc'] ?? 1)],
            ['who' => 'admin', 'uri' => '/disposals-export'],
            ['who' => 'admin', 'uri' => '/support'],
            ['who' => 'admin', 'uri' => '/support?scope=all&q=smoke&priority=medium&kind=incident&line=1&mine=1&unassigned=1&sla=warning'],
            ['who' => 'admin', 'uri' => '/support/new'],
            ['who' => 'admin', 'uri' => '/support/'.($this->ids['support_call'] ?? 1)],
            ['who' => 'admin', 'uri' => '/support/documents/'.($this->ids['support_doc'] ?? 1)],
            ['who' => 'admin', 'uri' => '/support/monitor'],
            ['who' => 'admin', 'uri' => '/support/monitor?days=90'],
            ['who' => 'admin', 'uri' => '/support/export'],
            ['who' => 'admin', 'uri' => '/support/settings'],
            ['who' => 'admin', 'uri' => '/incidents'],
            ['who' => 'admin', 'uri' => '/incidents?status=all'],
            ['who' => 'admin', 'uri' => '/incidents/'.($this->ids['incident'] ?? 1)],
            ['who' => 'admin', 'uri' => '/problems'],
            ['who' => 'admin', 'uri' => '/problems?status=all'],
            ['who' => 'admin', 'uri' => '/problems/'.($this->ids['problem'] ?? 1)],
            ['who' => 'admin', 'uri' => '/governance'],
            ['who' => 'admin', 'uri' => '/changes'],
            ['who' => 'admin', 'uri' => '/changes?show=all&type=normal'],
            ['who' => 'admin', 'uri' => '/changes/new'],
            ['who' => 'admin', 'uri' => '/changes/'.($this->ids['change'] ?? 1)],
            ['who' => 'admin', 'uri' => '/changes/'.($this->ids['change'] ?? 1).'/edit'],
            ['who' => 'admin', 'uri' => '/changes-policies'],
            ['who' => 'admin', 'uri' => '/releases'],
            ['who' => 'admin', 'uri' => '/releases/calendar'],
            ['who' => 'admin', 'uri' => '/releases/'.($this->ids['release'] ?? 1)],
            ['who' => 'admin', 'uri' => '/releases/documents/'.($this->ids['release_doc'] ?? 1)],
            ['who' => 'admin', 'uri' => '/contracts'],
            ['who' => 'admin', 'uri' => '/contracts/'.($this->ids['contract'] ?? 1)],
            ['who' => 'admin', 'uri' => '/timesheets'],
            ['who' => 'admin', 'uri' => '/timesheets/team'],
            ['who' => 'admin', 'uri' => '/timesheets/approvals'],
            ['who' => 'admin', 'uri' => '/timesheets/'.($this->ids['sheet'] ?? 1)],
            ['who' => 'admin', 'uri' => '/timesheets-export'],
            ['who' => 'admin', 'uri' => '/reviews'],
            ['who' => 'admin', 'uri' => '/reviews/'.($this->ids['review'] ?? 1)],
            ['who' => 'admin', 'uri' => '/reviews/'.($this->ids['review'] ?? 1).'/export'],
            ['who' => 'admin', 'uri' => '/reports'],
            ['who' => 'admin', 'uri' => '/reports/assets'],
            ['who' => 'admin', 'uri' => '/reports/saved/'.($this->ids['saved_report'] ?? 1), 'expect' => 302],
            ['who' => 'admin', 'uri' => '/reports/assets?group=department&columns[]=department&columns[]=acquisition_cost'],
            ['who' => 'admin', 'uri' => '/reports/assets/print'],
            ['who' => 'admin', 'uri' => '/reports/assets/export?format=csv'],
            ['who' => 'admin', 'uri' => '/reports/assets/export?format=xlsx'],
            ['who' => 'admin', 'uri' => '/reports/audit'],
            ['who' => 'admin', 'uri' => '/reports/support?group=priority'],
            ['who' => 'admin', 'uri' => '/reports/exceptions'],
            ['who' => 'admin', 'uri' => '/reports/verification'],
            ['who' => 'admin', 'uri' => '/dashboards'],
            ['who' => 'admin', 'uri' => '/dashboards/executive'],
            ['who' => 'admin', 'uri' => '/dashboards/asset-manager'],
            ['who' => 'admin', 'uri' => '/dashboards/finance'],
            ['who' => 'admin', 'uri' => '/dashboards/verification'],
            ['who' => 'admin', 'uri' => '/dashboards/support'],
            ['who' => 'admin', 'uri' => '/search'],
            ['who' => 'admin', 'uri' => '/search?q=smoke&go=0'],
            ['who' => 'admin', 'uri' => '/search?q=nothing-matches-this'],
            ['who' => 'admin', 'uri' => '/documents'],
            ['who' => 'admin', 'uri' => '/documents?type=asset&q=warranty'],
            ['who' => 'admin', 'uri' => '/documents/'.($this->ids['document'] ?? 1)],
            ['who' => 'admin', 'uri' => '/automation'],
            ['who' => 'admin', 'uri' => '/integrations'],
            ['who' => 'admin', 'uri' => '/integrations/api'],
            ['who' => 'admin', 'uri' => '/integrations/webhooks'],
            ['who' => 'admin', 'uri' => '/integrations/webhooks/'.($this->ids['webhook'] ?? 1)],
            ['who' => 'admin', 'uri' => '/integrations/sources'],
            ['who' => 'admin', 'uri' => '/integrations/sources/'.($this->ids['source'] ?? 1)],
            ['who' => 'guest', 'uri' => '/api/v1/openapi.json'],
            ['who' => 'guest', 'uri' => '/api/v1/me', 'expect' => 401],
            ['who' => 'norole', 'uri' => '/integrations', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/integrations/webhooks', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/integrations/sources', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/search', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/documents', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/automation', 'expect' => 403],
            ['who' => 'admin', 'uri' => '/maintenance'],
            ['who' => 'admin', 'uri' => '/maintenance?show=plans'],
            ['who' => 'admin', 'uri' => '/maintenance/'.($this->ids['work_order'] ?? 1)],
            ['who' => 'admin', 'uri' => '/operations'],
            ['who' => 'admin', 'uri' => '/operations/availability'],
            ['who' => 'admin', 'uri' => '/operations/storage'],
            ['who' => 'admin', 'uri' => '/operations/capacity'],
            ['who' => 'admin', 'uri' => '/operations/backups'],
            ['who' => 'admin', 'uri' => '/operations/notifications'],
            ['who' => 'admin', 'uri' => '/operations/settings'],
            ['who' => 'admin', 'uri' => '/operations/security'],
            ['who' => 'admin', 'uri' => '/account/notifications'],
            ['who' => 'norole', 'uri' => '/operations', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/maintenance', 'expect' => 403],
            ['who' => 'member', 'uri' => '/operations/settings', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/governance', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/reports', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/dashboards', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/changes', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/support', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/incidents', 'expect' => 403],
            ['who' => 'member', 'uri' => '/support', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/movements', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/conditions', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/disposals', 'expect' => 403],
            ['who' => 'member', 'uri' => '/movements', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/reconciliation', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/dashboard'],
            ['who' => 'norole', 'uri' => '/imports', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/quality', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/verification', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/assets', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/approvals', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/access', 'expect' => 403],
            ['who' => 'norole', 'uri' => '/audit', 'expect' => 403],
        ];
    }

    /** @return list<string> authenticated GET routes nobody opens */
    public function uncoveredRoutes(): array
    {
        $opened = array_map(fn (array $page) => $this->pattern($page['uri']), $this->pages());
        $uncovered = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $needsLogin = collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && (str_contains($m, 'Authenticate') || str_starts_with($m, 'auth')) && ! str_contains($m, 'RedirectIfAuthenticated'));

            // The API is opened with tokens, not with a signed-in session, and tests/Feature/Api walks every endpoint; its description is opened below as a page.
            if (! $needsLogin || array_key_exists($route->uri(), self::SKIPPED) || str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            if (! in_array($this->pattern('/'.$route->uri()), $opened, true)) {
                $uncovered[] = $route->uri();
            }
        }

        return array_values(array_unique($uncovered));
    }

    /** "/teams/12/edit" -> "teams/{}/edit" so URIs and route patterns compare. */
    private function pattern(string $uri): string
    {
        $path = trim((string) strtok($uri, '?'), '/');
        // A report or dashboard is named by its catalogue key, not a number: reports/assets/export and dashboards/finance stand for reports/{report}/export and dashboards/{dashboard}.
        $path = (string) preg_replace('#^(reports|dashboards)/(?!saved/)[a-z_-]+#', '$1/{}', $path);

        return (string) preg_replace(['/\{[^}]+\}/', '/(?<=\/|^)\d+(?=\/|$)/'], '{}', $path);
    }
}
