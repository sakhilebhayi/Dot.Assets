<?php

namespace Tests\Feature\Security;

use App\Enums\AssetCondition;
use App\Enums\DisposalMethod;
use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\Department;
use App\Models\WorkOrder;
use App\Services\Access\AccessResolver;
use App\Services\Condition\Conditions;
use App\Services\Disposal\Disposals;
use App\Services\Documents\Documents;
use App\Services\Governance\Contracts;
use App\Services\Governance\Releases;
use App\Services\Maintenance\Maintenance;
use App\Services\Maintenance\MaintenanceRefused;
use App\Services\Movement\Movements;
use App\Services\Register\AssetChanges;
use App\Services\Support\Incidents;
use App\Services\Support\Problems;
use App\Services\Verification\VerificationProjects;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * Round 3 review: the same leak (a department-narrowed role reading another department's data through a sibling screen) turned up in a different place every
 * round. Two guards close the class instead of the instance.
 *
 * 1. STRUCTURAL: every table that points at an asset must be classified below as covered by one named rule, or sit in a documented allow-list. A new table with
 *    an `asset_id` fails this test until someone says how a narrowed role is kept out of it.
 * 2. CRAWL: a record about department B, of every kind that links to an asset, is seeded; then every GET page is opened as each role narrowed to department A
 *    (with record numbers 1 to 3 in every address). No response may carry a marker from B. The unrestricted administrator must see every marker somewhere, so the
 *    crawl cannot pass by being blind.
 */
class LinkedRecordScopeTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    /**
     * Every table with an asset column, and the EXECUTABLE check that keeps a narrowed role out of other departments' rows (round 4: the classification used to be
     * a comment string, so `condition_assessments` could claim to be covered while its list pages were not). Each entry is one of:
     *  - ['marker', 'MARKER-...']: a record of this kind about department B is seeded with that marker; the crawl must show it to the administrator and to nobody narrowed to A;
     *  - ['door', '/uri']: the page is a company-wide door; a role narrowed to A must be refused it;
     *  - ['parent', 'table']: reached only through another classified table that is covered.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const ASSET_TABLES = [
        'assets' => ['marker', 'MARKER-ASSET-B'],
        'asset_changes' => ['parent', 'assets'],
        'asset_sources' => ['parent', 'assets'],
        'approval_requests' => ['marker', 'MARKER-PENDING-B'],
        'support_call_assets' => ['marker', 'MARKER-CALL-B'],
        'change_assets' => ['marker', 'MARKER-CHANGE-B'],
        'work_orders' => ['marker', 'MARKER-WORKORDER-B'],
        'maintenance_plans' => ['marker', 'MARKER-PLAN-B'],
        'movement_items' => ['marker', 'MARKER-MOVEMENT-REASON-B'],
        'condition_assessments' => ['marker', 'MARKER-CONDITION-NOTE-B'],
        'disposals' => ['marker', 'MARKER-DISPOSAL-B'],
        'verification_records' => ['marker', 'MARKER-VERIFICATION-B'],
        'verification_discrepancies' => ['parent', 'verification_records'],
        'verification_photos' => ['parent', 'verification_records'],
        'reconciliation_exceptions' => ['door', '/reconciliation'],
        'match_links' => ['parent', 'reconciliation_exceptions'],
        'financial_register_lines' => ['parent', 'reconciliation_exceptions'],
        'ledger_lines' => ['parent', 'reconciliation_exceptions'],
        'roll_forward_lines' => ['parent', 'reconciliation_exceptions'],
        'import_effects' => ['door', '/imports'],
        'import_issues' => ['parent', 'import_effects'],
        'register_documents' => ['marker', 'MARKER-DOCUMENT-B'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpGovernance();
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    public function test_every_table_that_points_at_an_asset_is_classified(): void
    {
        $found = [];

        foreach (Schema::getTables() as $table) {
            $name = $table['name'];

            if (Schema::hasColumn($name, 'asset_id') || Schema::hasColumn($name, 'open_asset_id')) {
                $found[] = $name;
            }
        }

        $unclassified = array_values(array_diff($found, array_keys(self::ASSET_TABLES)));
        sort($unclassified);

        $this->assertSame([], $unclassified, 'These tables point at an asset but say nothing about how a narrowed role is kept out of other departments\' rows. Classify them in LinkedRecordScopeTest::ASSET_TABLES with a marker the crawl can look for, a company-wide door, or a covered parent: '.implode(', ', $unclassified));
    }

    public function test_every_classification_is_executable_not_a_label(): void
    {
        $markers = array_keys($this->seedDepartmentB());

        foreach (self::ASSET_TABLES as $table => [$kind, $value]) {
            if ($kind === 'marker') {
                $this->assertContains($value, $markers, "{$table} is classified by marker {$value} but nothing seeds it: the crawl would pass without looking at this table");
            } elseif ($kind === 'parent') {
                $this->assertArrayHasKey($value, self::ASSET_TABLES, "{$table} names parent {$value}, which is not classified");
                $this->assertNotSame('parent', self::ASSET_TABLES[$value][0], "{$table} sits behind a chain of parents with no executable check at the end");
            } else {
                $this->assertSame('door', $kind);
            }
        }

        // The doors: a role narrowed to department A is refused each one.
        $a = $this->inOrg(fn () => Department::query()->where('code', 'FINA')->firstOrFail());
        $narrowed = $this->member($this->team, Role::AssetManager, (int) $a->id);

        foreach (self::ASSET_TABLES as $table => [$kind, $value]) {
            if ($kind === 'door') {
                $this->assertContains($this->actingAs($narrowed)->get($value)->getStatusCode(), [403, 404], "{$table}: {$value} should be closed to a role narrowed to one department");
            }
        }
    }

    public function test_the_company_wide_records_are_closed_by_their_permissions(): void
    {
        foreach ([
            Permission::IncidentsManage, Permission::ProblemsView, Permission::ProblemsManage, Permission::ReleasesView, Permission::ReleasesManage, Permission::ReleasesTest,
            Permission::ReleasesSignoff, Permission::ReleasesDeploy, Permission::ContractsView, Permission::ContractsManage, Permission::TimesheetsView,
            Permission::TimesheetsApprove, Permission::TimesheetsExport, Permission::ReviewsView, Permission::ReviewsGenerate, Permission::ReviewsSignoff, Permission::GovernanceView,
        ] as $permission) {
            $this->assertTrue($permission->isOrganisationWide(), "{$permission->value} gathers work across assets and must be a company-wide door");
        }
    }

    public function test_the_one_rule_for_records_with_an_asset_column(): void
    {
        $department = $this->structure($this->team, 'A')['department'];
        $other = $this->structure($this->team, 'B')['department'];
        $mine = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Mine', 'department_id' => $department->id]);
        $theirs = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Theirs', 'department_id' => $other->id]);
        $narrowed = $this->member($this->team, Role::AssetManager, (int) $department->id);
        $access = app(AccessResolver::class);

        $this->inOrg(function () use ($access, $narrowed, $mine, $theirs): void {
            $this->assertTrue($access->coversAsset($narrowed, Permission::MaintenanceView, $mine));
            $this->assertFalse($access->coversAsset($narrowed, Permission::MaintenanceView, $theirs));
            $this->assertFalse($access->coversAsset($narrowed, Permission::MaintenanceView, null), 'no asset means company-wide: not for a narrowed role');

            $app = app(Maintenance::class);
            $own = $app->raise($this->admin, ['asset_id' => $mine->id, 'title' => 'Own', 'due_on' => '2026-12-20']);
            $app->raise($this->admin, ['asset_id' => $theirs->id, 'title' => 'Theirs', 'due_on' => '2026-12-20']);
            $titles = $access->limitByAssetColumn(WorkOrder::query(), $narrowed, Permission::MaintenanceView)->pluck('title')->all();

            $this->assertSame(['Own'], $titles);
            $this->assertSame($own->id, $access->limitByAssetColumn(WorkOrder::query(), $narrowed, Permission::MaintenanceView)->value('id'));
        });
    }

    public function test_a_narrowed_role_cannot_raise_work_on_another_departments_asset(): void
    {
        $department = $this->structure($this->team, 'A')['department'];
        $other = $this->structure($this->team, 'B')['department'];
        $theirs = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Theirs', 'department_id' => $other->id]);
        $narrowed = $this->member($this->team, Role::AssetManager, (int) $department->id);

        $this->actingAs($narrowed)->post(route('maintenance.store'), ['asset_number' => $theirs->asset_number, 'title' => 'Sneaky', 'due_on' => '2026-12-20'])
            ->assertSessionHasErrors('maintenance');
        $this->assertSame(0, $this->inOrg(fn () => WorkOrder::query()->count()));

        $this->inOrg(function () use ($narrowed, $theirs): void {
            $this->assertThrows(fn () => app(Maintenance::class)->raise($narrowed, ['asset_id' => $theirs->id, 'title' => 'Sneaky', 'due_on' => '2026-12-20']), MaintenanceRefused::class);
            $this->assertThrows(fn () => app(Maintenance::class)->createPlan($narrowed, ['name' => 'Wide', 'asset_category_id' => $theirs->category_id, 'interval_days' => 30]), MaintenanceRefused::class);
        });
    }

    /** @var list<string> addresses of the seeded records themselves (their ids can be well past 3) */
    private array $seededAddresses = [];

    /** @return array<string, string> marker => the kind of record it hides in */
    private function seedDepartmentB(): array
    {
        $a = $this->structure($this->team, 'A');
        $b = $this->structure($this->team, 'B');
        $c = $this->structure($this->team, 'C');
        $inService = ['lifecycle' => 'in_service', 'cost_centre_id' => $b['cost_centre']->id, 'location_id' => $b['location']->id, 'category_id' => $b['category']->id, 'custodian_id' => $b['custodian']->id];
        $assetB = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'MARKER-ASSET-B', 'department_id' => $b['department']->id] + $inService);
        $assetOwn = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Own laptop A', 'department_id' => $a['department']->id, 'lifecycle' => 'in_service', 'cost_centre_id' => $a['cost_centre']->id, 'location_id' => $a['location']->id, 'category_id' => $a['category']->id, 'custodian_id' => $a['custodian']->id]);
        $assetForDisposal = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'MARKER-CONDITION-DUE-B', 'department_id' => $b['department']->id] + $inService);

        $call = $this->logCall($this->admin, ['title' => 'MARKER-CALL-B', 'asset_ids' => [(int) $assetB->id]]);
        $change = $this->change($this->engineer, $assetB, ['title' => 'MARKER-CHANGE-B']);

        $this->inOrg(function () use ($assetB, $assetOwn, $assetForDisposal, $b, $c, $call, $change): void {
            app(Maintenance::class)->raise($this->admin, ['asset_id' => $assetB->id, 'title' => 'MARKER-WORKORDER-B', 'due_on' => '2026-12-20', 'support_call_id' => $call->id]);
            app(Maintenance::class)->createPlan($this->admin, ['name' => 'MARKER-PLAN-B', 'asset_id' => $assetB->id, 'interval_days' => 30]);
            app(Incidents::class)->declare($this->admin, 'MARKER-INCIDENT-B', 2, 'MARKER-INCIDENT-SUMMARY-B', null, [$call->id]);
            app(Problems::class)->create($this->admin, 'MARKER-PROBLEM-B', 'MARKER-PROBLEM-STATEMENT-B', null, [$call->id]);
            $release = app(Releases::class)->create($this->admin, 'MARKER-RELEASE-B', '1.0', 'Notes', null);
            app(Releases::class)->attach($release, ChangeRequest::query()->findOrFail($change->id), $this->admin);
            app(Contracts::class)->create($this->admin, ['vendor' => 'MARKER-VENDOR-B', 'title' => 'MARKER-CONTRACT-B', 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'renewal_notice_days' => 60, 'monthly_fee' => '100']);

            // Round 4: an assessment of an in-service asset (the condition pages list these), a movement that carries one of A's assets AND one of B's, a disposal,
            // a pending change to the register, a document on the asset and a verification project of department B.
            $assessment = app(Conditions::class)->assess($this->admin, $assetB, AssetCondition::Poor, 'MARKER-CONDITION-NOTE-B');
            $movement = app(Movements::class)->request($this->admin, [(int) $assetOwn->id, (int) $assetB->id], ['location_id' => $c['location']->id], 'MARKER-MOVEMENT-REASON-B', now()->addDays(3)->toDateString());
            $disposal = app(Disposals::class)->request($this->admin, $assetForDisposal, DisposalMethod::Scrap, 'MARKER-DISPOSAL-B', now()->addDays(3)->toDateString());
            app(AssetChanges::class)->create($this->admin, ['description' => 'MARKER-PENDING-B', 'acquisition_cost_cents' => 100, 'current_value_cents' => 100, 'department_id' => $b['department']->id]);
            $document = app(Documents::class)->attach($this->admin, 'asset', $assetB, UploadedFile::fake()->createWithContent('Warranty.pdf', "%PDF-1.4\n% x\n%%EOF"), 'MARKER-DOCUMENT-B');
            app(VerificationProjects::class)->create($this->admin, ['name' => 'MARKER-VERIFICATION-B', 'department_id' => $b['department']->id, 'period_start' => now()->toDateString(), 'period_end' => now()->addDays(10)->toDateString()]);

            $this->seededAddresses = [
                route('conditions.assess', $assetB, false), route('conditions.index', ['view' => 'recent'], false), route('conditions.index', ['view' => 'deteriorated'], false),
                route('movements.show', $movement, false), route('disposals.show', $disposal, false), route('documents.show', $document, false), route('assets.show', $assetB, false),
                route('verification.index', [], false), route('maintenance.index', ['show' => 'plans'], false),
            ];
            unset($assessment);
        });

        return [
            'MARKER-ASSET-B' => 'asset', 'MARKER-CALL-B' => 'support call', 'MARKER-CHANGE-B' => 'change', 'MARKER-WORKORDER-B' => 'work order', 'MARKER-PLAN-B' => 'maintenance plan',
            'MARKER-INCIDENT-B' => 'incident', 'MARKER-PROBLEM-B' => 'problem', 'MARKER-RELEASE-B' => 'release', 'MARKER-CONTRACT-B' => 'contract',
            'MARKER-CONDITION-NOTE-B' => 'condition assessment', 'MARKER-CONDITION-DUE-B' => 'asset due for assessment', 'MARKER-MOVEMENT-REASON-B' => 'movement', 'MARKER-DISPOSAL-B' => 'disposal', 'MARKER-PENDING-B' => 'pending approval',
            'MARKER-DOCUMENT-B' => 'document', 'MARKER-VERIFICATION-B' => 'verification project',
        ];
    }

    /** @return list<string> every GET page address, each record number tried as 1, 2 and 3 */
    private function crawlAddresses(): array
    {
        $out = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            if (! in_array('GET', $route->methods(), true) || str_starts_with($uri, 'api/') || str_starts_with($uri, 'sanctum') || str_contains($uri, 'logout') || str_starts_with($uri, '_')) {
                continue;
            }

            if (in_array('signed', $route->gatherMiddleware(), true)) {
                continue;
            }

            if (! str_contains($uri, '{')) {
                $out[] = '/'.$uri;

                continue;
            }

            // Only addresses whose every placeholder is a record number.
            $numeric = true;

            foreach ($route->parameterNames() as $name) {
                if (($route->wheres[$name] ?? null) !== '[0-9]+') {
                    $numeric = false;
                }
            }

            if (! $numeric) {
                continue;
            }

            foreach ([1, 2, 3] as $id) {
                $out[] = '/'.preg_replace('/\{[^}]+\}/', (string) $id, $uri);
            }
        }

        return array_values(array_unique($out));
    }

    public function test_no_page_shows_another_departments_record_to_a_role_narrowed_to_one_department(): void
    {
        $markers = $this->seedDepartmentB();
        $addresses = array_values(array_unique(array_merge($this->crawlAddresses(), $this->seededAddresses)));
        $this->assertGreaterThan(150, count($addresses), 'the crawl found the pages');

        $a = $this->inOrg(fn () => Department::query()->where('code', 'FINA')->firstOrFail());
        $roles = [Role::SystemAdministrator, Role::AssetManager, Role::FinanceManager, Role::Executive, Role::ServiceDesk, Role::Auditor, Role::ReadOnly, Role::ServiceEngineer, Role::ServiceConsultant, Role::VerificationOfficer];
        $leaks = [];

        foreach ($roles as $role) {
            $person = $this->member($this->team, $role, (int) $a->id);

            foreach ($addresses as $uri) {
                $response = $this->actingAs($person)->get($uri);

                if ($response->getStatusCode() !== 200) {
                    continue;
                }

                $body = $response->getContent();

                foreach (array_keys($markers) as $marker) {
                    if (is_string($body) && str_contains($body, $marker)) {
                        $leaks[] = "{$role->value} saw {$marker} at {$uri}";
                    }
                }
            }
        }

        $this->assertSame([], $leaks, "A role narrowed to department A read department B's records:\n".implode("\n", $leaks));

        // Control: the unrestricted administrator sees every kind of marker somewhere, so the crawl is not blind.
        $seen = [];

        foreach ($addresses as $uri) {
            $body = $this->actingAs($this->admin)->get($uri)->getContent();

            foreach (array_keys($markers) as $marker) {
                if (is_string($body) && str_contains($body, $marker)) {
                    $seen[$marker] = true;
                }
            }
        }

        $this->assertSame([], array_values(array_diff(array_keys($markers), array_keys($seen))), 'the administrator should see every seeded marker, or the crawl proves nothing');
    }
}
