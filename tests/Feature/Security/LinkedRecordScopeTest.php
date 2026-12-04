<?php

namespace Tests\Feature\Security;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\ChangeRequest;
use App\Models\Department;
use App\Models\WorkOrder;
use App\Services\Access\AccessResolver;
use App\Services\Governance\Contracts;
use App\Services\Governance\Releases;
use App\Services\Maintenance\Maintenance;
use App\Services\Maintenance\MaintenanceRefused;
use App\Services\Support\Incidents;
use App\Services\Support\Problems;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
     * Every table with an asset column, and the rule that keeps a narrowed role out of other departments' rows. The rules:
     *  - register: the asset itself is cut by AccessResolver::limitAssets (global Asset visibility) and every list joins through it;
     *  - limitByAssetColumn: AccessResolver::limitByAssetColumn on the table's asset_id (maintenance);
     *  - limitLinkedRecords: AccessResolver::limitLinkedRecords on a pivot (support calls, changes);
     *  - company-wide: the page is a company-wide door (Permission::isOrganisationWide), closed to a narrowed role;
     *  - parent: reached only through a parent record that is itself covered, never listed on its own.
     *
     * @var array<string, string>
     */
    private const ASSET_TABLES = [
        'assets' => 'register',
        'asset_changes' => 'parent: an asset change is shown through its asset, which the register cuts',
        'approval_requests' => 'parent: approvals are shown through the asset or the change they decide',
        'support_call_assets' => 'limitLinkedRecords',
        'change_assets' => 'limitLinkedRecords',
        'work_orders' => 'limitByAssetColumn',
        'maintenance_plans' => 'limitByAssetColumn',
        'movement_items' => 'limitLinkedRecords: the movement list keeps only movements whose items are inside the role (see MovementPolicy)',
        'condition_assessments' => 'register: ConditionPolicy checks canOn for the asset',
        'disposals' => 'register: DisposalPolicy checks canOn for the asset',
        'verification_records' => 'parent: shown through its verification project, which is cut by VerificationProjectPolicy',
        'verification_discrepancies' => 'parent: shown through its verification project',
        'verification_photos' => 'parent: shown through its verification record',
        'reconciliation_exceptions' => 'company-wide: reconciliation is a whole-company area',
        'match_links' => 'company-wide: reconciliation is a whole-company area',
        'financial_register_lines' => 'company-wide: reconciliation is a whole-company area',
        'ledger_lines' => 'company-wide: reconciliation is a whole-company area',
        'roll_forward_lines' => 'company-wide: reconciliation is a whole-company area',
        'import_effects' => 'company-wide: imports are a whole-company area',
        'import_issues' => 'company-wide: imports are a whole-company area',
        'register_documents' => 'parent: DocumentPolicy follows the thing the document belongs to',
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

        $this->assertSame([], $unclassified, 'These tables point at an asset but say nothing about how a narrowed role is kept out of other departments\' rows. Classify them in LinkedRecordScopeTest::ASSET_TABLES and cover them with limitByAssetColumn, limitLinkedRecords or a company-wide permission: '.implode(', ', $unclassified));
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

    /** @return array<string, string> marker => the kind of record it hides in */
    private function seedDepartmentB(): array
    {
        $a = $this->structure($this->team, 'A');
        $b = $this->structure($this->team, 'B');
        $assetB = $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'MARKER-ASSET-B', 'department_id' => $b['department']->id]);
        $this->approvedAsset($this->team, $this->admin, $this->assetManager, ['description' => 'Own laptop A', 'department_id' => $a['department']->id]);

        $call = $this->logCall($this->admin, ['title' => 'MARKER-CALL-B', 'asset_ids' => [(int) $assetB->id]]);
        $change = $this->change($this->engineer, $assetB, ['title' => 'MARKER-CHANGE-B']);

        $this->inOrg(function () use ($assetB, $call, $change): void {
            app(Maintenance::class)->raise($this->admin, ['asset_id' => $assetB->id, 'title' => 'MARKER-WORKORDER-B', 'due_on' => '2026-12-20', 'support_call_id' => $call->id]);
            app(Maintenance::class)->createPlan($this->admin, ['name' => 'MARKER-PLAN-B', 'asset_id' => $assetB->id, 'interval_days' => 30]);
            app(Incidents::class)->declare($this->admin, 'MARKER-INCIDENT-B', 2, 'MARKER-INCIDENT-SUMMARY-B', null, [$call->id]);
            app(Problems::class)->create($this->admin, 'MARKER-PROBLEM-B', 'MARKER-PROBLEM-STATEMENT-B', null, [$call->id]);
            $release = app(Releases::class)->create($this->admin, 'MARKER-RELEASE-B', '1.0', 'Notes', null);
            app(Releases::class)->attach($release, ChangeRequest::query()->findOrFail($change->id), $this->admin);
            app(Contracts::class)->create($this->admin, ['vendor' => 'MARKER-VENDOR-B', 'title' => 'MARKER-CONTRACT-B', 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'renewal_notice_days' => 60, 'monthly_fee' => '100']);
        });

        return [
            'MARKER-ASSET-B' => 'asset', 'MARKER-CALL-B' => 'support call', 'MARKER-CHANGE-B' => 'change', 'MARKER-WORKORDER-B' => 'work order', 'MARKER-PLAN-B' => 'maintenance plan',
            'MARKER-INCIDENT-B' => 'incident', 'MARKER-PROBLEM-B' => 'problem', 'MARKER-RELEASE-B' => 'release', 'MARKER-CONTRACT-B' => 'contract',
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
        $addresses = $this->crawlAddresses();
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
