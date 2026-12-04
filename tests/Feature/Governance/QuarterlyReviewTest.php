<?php

namespace Tests\Feature\Governance;

use App\Enums\ReviewStatus;
use App\Enums\Role;
use App\Models\SlaReview;
use App\Models\SupportCall;
use App\Services\Governance\GovernanceRefused;
use App\Services\Governance\QuarterlyReviews;
use App\Services\Governance\SatisfactionRatings;
use App\Services\Support\SupportCalls;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;

/**
 * Spec sections 39 and 40, from a planted quarter. Q3 2026 (Johannesburg): call A answered and fixed inside its targets and rated 5; call B answered and
 * fixed a week late. Support hours are 08:30 to 16:30, Monday to Friday; a medium call is answered within 180 working minutes and fixed within 480.
 */
class QuarterlyReviewTest extends TestCase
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

    /** @return array{0: SupportCall, 1: SupportCall} */
    private function plantTheQuarter(): array
    {
        $calls = app(SupportCalls::class);

        // Monday 14 September 2026.
        $this->at('2026-09-14 09:00');
        $a = $this->logCall($this->requester, ['title' => 'Call A']);
        $this->at('2026-09-14 09:10');
        $this->inOrg(function () use ($calls, $a) {
            $calls->assign($a, $this->desk, $this->engineer);
            $calls->start($a->refresh(), $this->engineer);
        });
        $this->at('2026-09-14 11:00');
        $this->inOrg(fn () => $calls->resolve($a->refresh(), $this->engineer, 'Cleared the jam.'));
        $this->at('2026-09-14 11:30');
        $this->inOrg(fn () => app(SatisfactionRatings::class)->rate($a->refresh(), $this->requester, 5, 'Quick, thank you.'));

        $this->at('2026-09-14 10:00');
        $b = $this->logCall($this->other, ['title' => 'Call B']);
        $this->at('2026-09-21 09:00');
        $this->inOrg(function () use ($calls, $b) {
            $calls->assign($b, $this->desk, $this->engineer);
            $calls->start($b->refresh(), $this->engineer);
        });
        $this->at('2026-09-22 10:00');
        $this->inOrg(fn () => $calls->resolve($b->refresh(), $this->engineer, 'Replaced the roller.'));

        $this->at('2026-12-07 10:00');

        return [$a->refresh(), $b->refresh()];
    }

    private function reviews(): QuarterlyReviews
    {
        return app(QuarterlyReviews::class);
    }

    public function test_the_figures_are_counted_from_the_real_calls_of_the_quarter(): void
    {
        $this->plantTheQuarter();

        $review = $this->inOrg(fn () => $this->reviews()->generate($this->executive, 2026, 3));
        $m = $review->metrics;

        $this->assertSame(2, $m['calls']['total']);
        $this->assertSame(2, $m['service']['measured']);
        $this->assertSame(1, $m['service']['response_met']);
        $this->assertSame(1, $m['service']['resolution_met']);
        $this->assertEquals(50, $m['service']['response_percent']);
        $this->assertEquals(50, $m['service']['resolution_percent']);
        $this->assertSame(1, $m['satisfaction']['rated']);
        $this->assertEquals(5, $m['satisfaction']['satisfaction_average']);
        $this->assertNull($m['availability']['percent'], 'no heartbeat was recorded in the quarter, so no availability is claimed');
        $this->assertSame('2026-07-01', $review->period_start->toDateString());
        $this->assertSame('2026-09-30', $review->period_end->toDateString());
        $this->assertNull($m['trend']['response_percent']['change'], 'no earlier quarter, no change worked out');
    }

    public function test_a_quarter_that_has_not_ended_cannot_be_reviewed(): void
    {
        $this->inOrg(function () {
            $this->expectException(GovernanceRefused::class);
            $this->expectExceptionMessage('not ended');
            $this->reviews()->generate($this->executive, 2026, 4);
        });
    }

    public function test_the_figures_are_fixed_even_if_the_calls_change_afterwards(): void
    {
        [$a] = $this->plantTheQuarter();
        $review = $this->inOrg(fn () => $this->reviews()->generate($this->executive, 2026, 3));

        $a->forceFill(['resolution_due_at' => '2026-09-14 06:00:00'])->save();

        $this->assertSame(1, $review->refresh()->metrics['service']['resolution_met']);

        $this->expectException(QueryException::class);
        DB::table('sla_reviews')->where('id', $review->id)->update(['metrics' => '{}']);
    }

    public function test_generating_again_makes_a_new_version_until_one_is_signed_off(): void
    {
        $this->plantTheQuarter();

        $this->inOrg(function () {
            $one = $this->reviews()->generate($this->executive, 2026, 3);
            $two = $this->reviews()->generate($this->executive, 2026, 3);

            $this->assertSame([1, 2], [$one->version, $two->version]);
            $this->assertNotSame($one->reference, $two->reference);
        });
    }

    public function test_the_summary_comes_first_and_a_different_person_signs(): void
    {
        $this->plantTheQuarter();

        $this->inOrg(function () {
            $review = $this->reviews()->generate($this->executive, 2026, 3);

            try {
                $this->reviews()->signOff($review, $this->secondExecutive);
                $this->fail('write the summary first');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('summary', $e->getMessage());
            }

            $this->reviews()->writeNarrative($review->refresh(), $this->executive, ['summary' => 'Half the calls met their targets.', 'concerns' => 'Call B waited a week.']);

            try {
                $this->reviews()->signOff($review->refresh(), $this->executive);
                $this->fail('the person who generated it cannot sign it');
            } catch (GovernanceRefused) {
                $this->assertSame(ReviewStatus::Draft, $review->refresh()->status);
            }

            $this->assertSame(ReviewStatus::SignedOff, $this->reviews()->signOff($review->refresh(), $this->secondExecutive)->status);
        });
    }

    public function test_a_signed_off_review_is_final_in_the_service_and_in_the_database(): void
    {
        $this->plantTheQuarter();

        $review = $this->inOrg(function () {
            $review = $this->reviews()->generate($this->executive, 2026, 3);
            $this->reviews()->writeNarrative($review, $this->executive, ['summary' => 'Done.']);

            return $this->reviews()->signOff($review->refresh(), $this->secondExecutive);
        });

        $this->inOrg(function () use ($review) {
            try {
                $this->reviews()->writeNarrative($review->refresh(), $this->executive, ['summary' => 'Changed my mind.']);
                $this->fail('a signed-off review cannot change');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('signed-off', $e->getMessage());
            }

            try {
                $this->reviews()->generate($this->executive, 2026, 3);
                $this->fail('the quarter is final');
            } catch (GovernanceRefused $e) {
                $this->assertStringContainsString('final', $e->getMessage());
            }
        });

        $this->expectException(QueryException::class);
        DB::table('sla_reviews')->where('id', $review->id)->update(['narrative' => '{"summary":"x"}']);
    }

    public function test_only_the_requester_rates_and_only_once_and_only_when_resolved(): void
    {
        [$a, $b] = $this->plantTheQuarter();
        $open = $this->logCall($this->requester, ['title' => 'Still open']);

        $this->inOrg(function () use ($a, $b, $open) {
            $ratings = app(SatisfactionRatings::class);

            foreach ([[$b, $this->requester, 3, 'Only the person who logged'], [$a, $this->requester, 4, 'already'], [$open, $this->requester, 4, 'resolved'], [$b, $this->other, 6, '1 to 5']] as [$call, $who, $score, $words]) {
                try {
                    $ratings->rate($call->refresh(), $who, $score, null);
                    $this->fail("expected a refusal: {$words}");
                } catch (GovernanceRefused $e) {
                    $this->assertStringContainsString($words, $e->getMessage());
                }
            }

            $this->assertSame(3, $ratings->rate($b->refresh(), $this->other, 3, null)->satisfaction);
        });
    }

    public function test_another_company_cannot_open_the_review_or_its_download(): void
    {
        $this->plantTheQuarter();
        $review = $this->inOrg(fn () => $this->reviews()->generate($this->executive, 2026, 3));
        [$otherTeam] = $this->company('Globex');
        $other = $this->member($otherTeam, Role::SystemAdministrator);

        $this->actingAs($other)->get(route('reviews.show', $review))->assertNotFound();
        $this->actingAs($other)->get(route('reviews.export', $review))->assertNotFound();
        $this->assertSame(1, SlaReview::withoutGlobalScopes()->count());
    }

    public function test_the_page_and_the_download_show_the_planted_figures(): void
    {
        $this->plantTheQuarter();
        $review = $this->inOrg(fn () => $this->reviews()->generate($this->executive, 2026, 3));

        $this->actingAs($this->executive)->get(route('reviews.show', $review))->assertOk()->assertSee('Service levels')->assertSee('50%')->assertSee('No record');

        $csv = $this->actingAs($this->executive)->get(route('reviews.export', $review))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Calls logged",2', $csv);
        $this->assertStringContainsString('"Response within target (%)",50', $csv);
    }
}
