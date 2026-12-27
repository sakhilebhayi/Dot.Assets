<?php

declare(strict_types=1);

namespace App\Services\Governance;

use App\Enums\UatResult;
use App\Models\Release;
use App\Models\UatExecution;

/**
 * The gate a release must pass before it can be signed off, approved or deployed (spec section 25). It names every condition that is not met, in words the
 * release manager can act on. A change that is not yet approved, a required test that has not passed (its LATEST run counts), a pass rate under the
 * organisation's threshold, an open defect as bad as or worse than the blocking severity, or nothing to test, each stops the release.
 */
class ReleaseGate
{
    public function __construct(private readonly GovernanceDefaults $defaults) {}

    /**
     * @return array{met: bool, unmet: list<string>, passed: int, cases: int, percent: int|null, threshold: int}
     */
    public function check(Release $release): array
    {
        $settings = $this->defaults->settings();
        $unmet = [];

        $changes = $release->changes()->get();

        if ($changes->isEmpty()) {
            $unmet[] = 'The release has no change in it.';
        }

        foreach ($changes as $change) {
            if (! $change->status->isApprovedOrBeyond()) {
                $unmet[] = "{$change->reference} is not approved yet ({$change->status->label()}).";
            }
        }

        $cases = $release->cases()->orderBy('number')->get();

        if ($cases->isEmpty()) {
            $unmet[] = 'There is no user acceptance test to run.';
        }

        $latest = $this->latest($cases->pluck('id')->all());
        $passed = 0;

        foreach ($cases as $case) {
            $result = $latest[$case->getKey()] ?? null;

            if ($result === UatResult::Pass) {
                $passed++;
            } elseif ($case->required) {
                $unmet[] = 'Required test '.$case->number.' ('.$case->title.') '.($result === null ? 'has not been run.' : 'last '.strtolower($result->label()).'.');
            }
        }

        $percent = $cases->isEmpty() ? null : (int) floor(100 * $passed / $cases->count());

        if ($percent !== null && $percent < $settings->uat_pass_percent) {
            $unmet[] = "{$percent}% of the tests have passed; {$settings->uat_pass_percent}% are needed.";
        }

        $blocking = $release->defects()->whereIn('status', ['open', 'fixed'])->where('severity', '<=', $settings->defect_block_severity)->count();

        if ($blocking > 0) {
            $unmet[] = $blocking === 1 ? 'A serious defect is still open.' : "{$blocking} serious defects are still open.";
        }

        return ['met' => $unmet === [], 'unmet' => $unmet, 'passed' => $passed, 'cases' => $cases->count(), 'percent' => $percent, 'threshold' => $settings->uat_pass_percent];
    }

    /**
     * The newest result of each case.
     *
     * @param  list<int>  $caseIds
     * @return array<int, UatResult>
     */
    public function latest(array $caseIds): array
    {
        if ($caseIds === []) {
            return [];
        }

        $out = [];

        foreach (UatExecution::query()->whereIn('uat_case_id', $caseIds)->orderBy('id')->get(['uat_case_id', 'result']) as $run) {
            $out[$run->uat_case_id] = $run->result;
        }

        return $out;
    }
}
