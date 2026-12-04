<?php

namespace Tests\Feature\Governance;

use App\Enums\DefectStatus;
use App\Enums\ReleaseStatus;
use App\Enums\Role;
use App\Enums\UatResult;
use App\Models\Release;
use App\Services\Governance\GovernanceRefused;
use App\Services\Governance\ReleaseGate;
use App\Services\Governance\Releases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/** Spec section 25: nothing goes live until its changes are approved, its required tests have passed and different people have signed it off. */
class ReleaseGateTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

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

    private function releases(): Releases
    {
        return app(Releases::class);
    }

    /** A planned release managed by the consultant, with one change (approved or not) and the given number of tests. */
    private function release(bool $approvedChange = true, int $tests = 1): Release
    {
        return $this->inOrg(function () use ($approvedChange, $tests) {
            $release = $this->releases()->create($this->consultant, 'December release', '2.0', null, '2026-12-20');
            $change = $approvedChange ? $this->approvedChange() : $this->change();
            $this->releases()->attach($release, $change, $this->consultant);

            for ($i = 1; $i <= $tests; $i++) {
                $this->releases()->addCase($release, $this->consultant, "Test {$i}", 'Open it.', 'It opens.', true, null);
            }

            return $release->refresh();
        });
    }

    public function test_the_release_state_machine_matches_the_golden_table(): void
    {
        $table = [];

        foreach (ReleaseStatus::cases() as $status) {
            $table[$status->value] = array_map(fn (ReleaseStatus $s) => $s->value, $status->transitions());
        }

        $path = __DIR__.'/golden/release-transitions.json';
        $json = json_encode($table, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

        if (getenv('GOLDEN') === '1') {
            file_put_contents($path, $json);
        }

        $this->assertSame($json, file_get_contents($path), 'release-transitions.json is out of date. If the change is intended, regenerate it with GOLDEN=1 and review the diff.');
    }

    public function test_each_unmet_condition_is_named(): void
    {
        $release = $this->release(approvedChange: false, tests: 2);

        $gate = $this->inOrg(fn () => app(ReleaseGate::class)->check($release));

        $this->assertFalse($gate['met']);
        $text = implode(' | ', $gate['unmet']);
        $this->assertStringContainsString('is not approved yet', $text);
        $this->assertStringContainsString('Required test 1', $text);
        $this->assertStringContainsString('Required test 2', $text);
        $this->assertSame(0, $gate['passed']);
    }

    public function test_an_empty_release_has_nothing_to_go_live_and_nothing_to_test(): void
    {
        $release = $this->inOrg(fn () => $this->releases()->create($this->consultant, 'Empty', null, null, null));
        $gate = $this->inOrg(fn () => app(ReleaseGate::class)->check($release));

        $this->assertContains('The release has no change in it.', $gate['unmet']);
        $this->assertContains('There is no user acceptance test to run.', $gate['unmet']);
    }

    public function test_it_cannot_go_into_testing_without_a_test(): void
    {
        $release = $this->inOrg(fn () => $this->releases()->create($this->consultant, 'Empty', null, null, null));

        $this->inOrg(function () use ($release) {
            $this->expectException(GovernanceRefused::class);
            $this->releases()->transition($release, $this->consultant, ReleaseStatus::InUat);
        });
    }

    public function test_only_the_latest_run_of_a_test_counts(): void
    {
        $release = $this->release();

        $this->inOrg(function () use ($release) {
            $this->releases()->transition($release, $this->consultant, ReleaseStatus::InUat);
            $case = $release->cases()->firstOrFail();
            $this->releases()->run($case, $this->engineer, UatResult::Pass, null);
            $this->assertTrue(app(ReleaseGate::class)->check($release->refresh())['met']);

            $this->releases()->run($case, $this->engineer, UatResult::Fail, 'Broke again.');
            $gate = app(ReleaseGate::class)->check($release->refresh());
            $this->assertFalse($gate['met']);
            $this->assertStringContainsString('last fail', strtolower(implode(' ', $gate['unmet'])));
        });
    }

    public function test_a_serious_open_defect_blocks_the_release_until_it_is_closed(): void
    {
        $release = $this->release();

        $this->inOrg(function () use ($release) {
            $this->releases()->transition($release, $this->consultant, ReleaseStatus::InUat);
            $this->releases()->run($release->cases()->firstOrFail(), $this->engineer, UatResult::Pass, null);
            $defect = $this->releases()->logDefect($release->refresh(), $this->engineer, 'Data lost on save', null, 1);

            $this->assertStringContainsString('serious defect', implode(' ', app(ReleaseGate::class)->check($release->refresh())['unmet']));

            $this->releases()->setDefect($defect, $this->engineer, DefectStatus::Closed);
            $this->assertTrue(app(ReleaseGate::class)->check($release->refresh())['met']);
        });
    }

    public function test_the_whole_road_to_deployment_needs_three_different_people(): void
    {
        $release = $this->release();

        $this->inOrg(function () use ($release) {
            $this->releases()->transition($release, $this->consultant, ReleaseStatus::InUat);
            $this->releases()->run($release->cases()->firstOrFail(), $this->engineer, UatResult::Pass, null);
            $this->releases()->transition($release->refresh(), $this->consultant, ReleaseStatus::Ready);

            // The manager cannot sign off their own release; neither can the person who ran the tests.
            foreach ([$this->consultant, $this->engineer] as $notAllowed) {
                try {
                    $this->releases()->signOff($release->refresh(), $notAllowed);
                    $this->fail('a person involved cannot sign off');
                } catch (GovernanceRefused) {
                    $this->assertNull($release->refresh()->uat_signed_off_by);
                }
            }

            $this->releases()->signOff($release->refresh(), $this->executive);

            // The person who signed the testing off cannot also approve deployment.
            try {
                $this->releases()->transition($release->refresh(), $this->executive, ReleaseStatus::Approved);
                $this->fail('a different person approves deployment');
            } catch (GovernanceRefused) {
                $this->assertSame(ReleaseStatus::Ready, $release->refresh()->status);
            }

            $this->releases()->transition($release->refresh(), $this->secondExecutive, ReleaseStatus::Approved);
            $this->assertSame(ReleaseStatus::Deployed, $this->releases()->transition($release->refresh(), $this->secondExecutive, ReleaseStatus::Deployed)->status);
        });
    }

    public function test_another_company_cannot_open_the_release(): void
    {
        $release = $this->release();
        [$otherTeam] = $this->company('Globex');
        $other = $this->member($otherTeam, Role::SystemAdministrator);

        $this->actingAs($other)->get(route('releases.show', $release))->assertNotFound();
    }
}
