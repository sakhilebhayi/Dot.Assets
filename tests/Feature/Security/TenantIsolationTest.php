<?php

namespace Tests\Feature\Security;

use App\Models\Concerns\BelongsToOrganisation;
use App\Models\Scopes\OrganisationScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * P12: tenant isolation, two ways.
 *
 *   1. By schema: every table that has an organisation_id column is the table of a model that carries the organisation scope. A new table whose
 *      model forgot BelongsToOrganisation fails here, before it can leak.
 *   2. By fuzz: company A is built with real work in it (an asset, a support call, a change). The administrator of company B then opens EVERY page
 *      that takes a record in its address, with the numbers company A's records have, and is never served one.
 */
class TenantIsolationTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    /**
     * Tables that carry organisation_id and have no scoped model of their own, each with the reason it is safe. A new table does not belong here
     * unless it is one of these kinds: a pivot only ever reached through a scoped parent, a counter read by organisation, or a log that every reader filters by
     * organisation by name.
     *
     * @var array<string, string>
     */
    private const NOT_SCOPED_MODELS = [
        'change_assets' => 'pivot, reached through ChangeRequest',
        'change_calls' => 'pivot, reached through ChangeRequest',
        'change_problems' => 'pivot, reached through ChangeRequest',
        'support_call_assets' => 'pivot, reached through SupportCall',
        'verification_project_verifiers' => 'pivot, reached through VerificationProject',
        'reconciliation_counters' => 'a number sequence, read by organisation',
        'support_sequences' => 'a number sequence, read by organisation',
        'notification_deliveries' => 'delivery log, every reader filters by organisation',
        'security_events' => 'security log, the one reader shows this organisation and the organisation-less ones',
        'personal_access_tokens' => 'Sanctum tokens, ApiGate checks the token organisation on every request',
    ];

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    public function test_every_table_with_an_organisation_column_belongs_to_a_scoped_model(): void
    {
        $scopedTables = [];

        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            $scoped = in_array(BelongsToOrganisation::class, class_uses_recursive($class), true)
                || array_key_exists(OrganisationScope::class, (new $class)->getGlobalScopes());

            if ($scoped) {
                $scopedTables[] = (new $class)->getTable();
            }
        }

        $unscoped = [];

        foreach (Schema::getTables() as $table) {
            $name = $table['name'];

            if (Schema::hasColumn($name, 'organisation_id') && ! in_array($name, $scopedTables, true) && ! array_key_exists($name, self::NOT_SCOPED_MODELS)) {
                $unscoped[] = $name;
            }
        }

        $this->assertSame([], $unscoped, 'These tables hold organisation_id but no model with the organisation scope reads them: '.implode(', ', $unscoped));
    }

    public function test_another_companys_administrator_is_never_served_a_record_of_this_one(): void
    {
        $this->setUpGovernance();
        $asset = $this->asset('Core switch of company A');
        $this->logCall($this->requester, ['title' => 'Secret call of company A']);
        $this->approvedChange($asset);

        [$otherTeam, $otherOwner] = $this->company('Other Ltd');
        $this->actingAs($otherOwner)->get('/assets')->assertOk(); // first visit: administrator of company B
        $otherAdmin = User::query()->find($otherOwner->id);

        $served = [];
        $opened = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || ! str_contains($route->uri(), '{') || str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            foreach ([1, 2, 3] as $id) {
                $uri = '/'.preg_replace('/\{[^}]+\}/', (string) $id, $route->uri());
                $response = $this->actingAs($otherAdmin)->get($uri);
                $opened++;

                $this->assertLessThan(500, $response->getStatusCode(), "GET {$uri} failed for another company");

                if ($response->getStatusCode() === 200) {
                    $served[] = $uri;
                }

                foreach (['Core switch of company A', 'Secret call of company A', 'Replace the core switch'] as $secret) {
                    $this->assertStringNotContainsString($secret, (string) $response->getContent(), "GET {$uri} showed company A's data to company B");
                }
            }
        }

        $this->assertGreaterThan(100, $opened);
        $this->assertSame([], array_values(array_unique($served)), 'Pages that answered 200 for a record number company B does not own: '.implode(', ', array_unique($served)));
    }
}
