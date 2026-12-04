<?php

namespace Tests\Feature\Governance;

use App\Enums\DefectStatus;
use App\Enums\ReleaseStatus;
use App\Enums\Role;
use App\Enums\UatResult;
use App\Models\Release;
use App\Services\Governance\GovernanceDefaults;
use App\Services\Governance\GovernanceRefused;
use App\Services\Governance\ReleaseGate;
use App\Services\Governance\Releases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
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

    // ---- Round 3 review: the gate is ENFORCED where a release changes state, not only calculated ----

    public function test_a_release_whose_gate_is_unmet_cannot_become_ready_approved_or_deployed(): void
    {
        $release = $this->release();

        $this->inOrg(function () use ($release) {
            $this->releases()->transition($release, $this->consultant, ReleaseStatus::InUat);
            $this->releases()->run($release->cases()->firstOrFail(), $this->engineer, UatResult::Fail, 'It broke.');
            $release->refresh();

            try {
                $this->releases()->transition($release, $this->consultant, ReleaseStatus::Ready);
                $this->fail('a failed required test must block the move to ready');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('The release is not ready', $e->getMessage());
                $this->assertStringContainsString('Required test 1', $e->getMessage());
            }

            $this->assertSame(ReleaseStatus::InUat, $release->fresh()->status, 'the refusal left the release where it was');

            try {
                $this->releases()->signOff($release, $this->financeManager);
                $this->fail('testing cannot be signed off while the gate is unmet');
            } catch (GovernanceRefused) {
                // refused: it is not ready, so there is nothing to sign off
            }

            $this->assertNull($release->fresh()->uat_signed_off_by);
        });
    }

    public function test_a_serious_defect_after_sign_off_takes_the_release_back_to_testing(): void
    {
        $release = $this->release();

        $this->inOrg(function () use ($release) {
            $case = $release->cases()->firstOrFail();
            $this->releases()->transition($release, $this->consultant, ReleaseStatus::InUat);
            $this->releases()->run($case, $this->engineer, UatResult::Pass, null);
            $this->releases()->transition($release->refresh(), $this->consultant, ReleaseStatus::Ready);
            $this->releases()->signOff($release->refresh(), $this->financeManager);

            // A serious defect is logged after sign-off: approval and deployment must see the broken gate.
            $this->releases()->logDefect($release->refresh(), $this->engineer, 'Data lost on save', null, 1);

            // The defect sent the release back into testing and took the sign-off away; it cannot be approved or deployed from there.
            $this->assertSame(ReleaseStatus::InUat, $release->fresh()->status);
            $this->assertNull($release->fresh()->uat_signed_off_by);

            foreach ([ReleaseStatus::Approved, ReleaseStatus::Deployed] as $next) {
                try {
                    $this->releases()->transition($release->refresh(), $this->executive, $next);
                    $this->fail("moving to {$next->value} must be refused");
                } catch (GovernanceRefused) {
                    $this->assertSame(ReleaseStatus::InUat, $release->fresh()->status);
                }
            }

            $this->assertNull($release->fresh()->deployed_at);
        });
    }

    /** @return array<string, array{0: int, 1: int, 2: int, 3: bool}> passed, of, threshold, expected met */
    public static function thresholds(): array
    {
        return [
            'exactly at the threshold' => [3, 4, 75, true], 'one point over the pass rate' => [3, 4, 76, false], 'all of them against 100' => [4, 4, 100, true],
            'one short of all against 100' => [3, 4, 100, false], 'rounds down, never up' => [2, 3, 67, false], 'rounds down and still enough' => [2, 3, 66, true],
            'the default of 95 with 19 of 20' => [19, 20, 95, true], 'the default of 95 with 18 of 20' => [18, 20, 95, false],
        ];
    }

    #[DataProvider('thresholds')]
    public function test_the_pass_percentage_boundary_is_exact(int $passed, int $of, int $threshold, bool $met): void
    {
        $release = $this->inOrg(function () use ($of) {
            $release = $this->releases()->create($this->consultant, 'Boundary', null, null, null);
            $this->releases()->attach($release, $this->approvedChange(), $this->consultant);

            for ($i = 1; $i <= $of; $i++) {
                $this->releases()->addCase($release, $this->consultant, "Test {$i}", 'Open it.', 'It opens.', false, null);
            }

            return $release->refresh();
        });

        $this->inOrg(function () use ($release, $passed, $threshold, $met) {
            app(GovernanceDefaults::class)->settings()->forceFill(['uat_pass_percent' => $threshold])->save();
            $this->releases()->transition($release, $this->consultant, ReleaseStatus::InUat);

            foreach ($release->cases()->orderBy('number')->get() as $n => $case) {
                $this->releases()->run($case, $this->engineer, $n < $passed ? UatResult::Pass : UatResult::Fail, $n < $passed ? null : 'Did not work.');
            }

            $gate = app(ReleaseGate::class)->check($release->refresh());

            $this->assertSame($met, $gate['met'], json_encode($gate));
            $this->assertSame($threshold, $gate['threshold']);

            if (! $met) {
                $this->assertStringContainsString("{$threshold}% are needed", implode(' ', $gate['unmet']));
            }
        });
    }
}
