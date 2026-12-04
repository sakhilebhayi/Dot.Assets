<?php

namespace Tests\Feature\Verification;

use App\Enums\DiscrepancyType;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Custodian;
use App\Models\Location;
use App\Models\VerificationDiscrepancy;
use App\Models\VerificationRecord;
use App\Services\Verification\VerificationSync;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

/** What the server does with scans from a device: idempotent, one verdict per item, the server's own lookup, and a discrepancy (never a silent change) for every disagreement. */
class SyncTest extends TestCase
{
    use BuildsVerification;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpVerification();
    }

    protected function tearDown(): void
    {
        $this->tearDownVerification();
        parent::tearDown();
    }

    /** @return list<string> */
    private function types(?int $assetId = null): array
    {
        return CurrentOrganisation::run($this->team->id, fn () => VerificationDiscrepancy::query()->when($assetId, fn ($q) => $q->where('asset_id', $assetId))->pluck('type')->map(fn ($t) => $t->value)->sort()->values()->all());
    }

    private function records(): int
    {
        return CurrentOrganisation::run($this->team->id, fn () => VerificationRecord::query()->count());
    }

    public function test_a_scan_that_matches_the_register_is_recorded_without_a_discrepancy(): void
    {
        $project = $this->project();
        $loc = $this->structure['location']->id;

        $r = $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['location_id' => $loc, 'condition' => 'good', 'custodian_confirmed' => true])]);

        $this->assertSame('recorded', $r[0]['status']);
        $this->assertSame($this->assets[0]->asset_number, $r[0]['asset']['number']);
        $this->assertSame([], $r[0]['discrepancies']);
        $this->assertSame(1, $this->records());
    }

    public function test_a_replay_of_the_same_key_changes_nothing(): void
    {
        $project = $this->project();
        $item = $this->scan($project, $this->assets[0]->barcode, ['condition' => 'poor']);

        $first = $this->send($this->verifier, [$item]);
        $again = $this->send($this->verifier, [$item, $item]);

        $this->assertSame('recorded', $first[0]['status']);
        $this->assertSame(['duplicate', 'duplicate'], array_column($again, 'status'));
        $this->assertSame($first[0]['record_id'], $again[0]['record_id']);
        $this->assertSame(1, $this->records());
        $this->assertSame([DiscrepancyType::ConditionChange->value], $this->types());
    }

    public function test_a_late_replay_of_an_older_scan_does_not_push_a_newer_one_aside(): void
    {
        $project = $this->project();
        $newer = $this->scan($project, $this->assets[0]->barcode, ['verified_at' => now()->subMinutes(5)->toIso8601String(), 'condition' => 'fair']);
        $older = $this->scan($project, $this->assets[0]->barcode, ['verified_at' => now()->subHours(3)->toIso8601String(), 'condition' => 'poor']);

        $this->send($this->otherVerifier, [$newer]);
        $this->send($this->verifier, [$older]);

        CurrentOrganisation::run($this->team->id, function () use ($newer, $older): void {
            $this->assertSame(2, VerificationRecord::query()->count());
            $current = VerificationRecord::query()->where('is_current', true)->get();
            $this->assertCount(1, $current);
            $this->assertSame($newer['key'], $current->first()->idempotency_key);
            $this->assertNotSame($older['key'], $current->first()->idempotency_key);
        });
    }

    public function test_a_second_scan_of_the_same_asset_replaces_the_first_as_current_and_keeps_it(): void
    {
        $project = $this->project();
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['verified_at' => now()->subHour()->toIso8601String()])]);
        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode)]);

        CurrentOrganisation::run($this->team->id, function (): void {
            $this->assertSame(2, VerificationRecord::query()->count());
            $this->assertSame(1, VerificationRecord::query()->where('is_current', true)->count());
        });
    }

    public function test_one_bad_item_never_costs_the_others(): void
    {
        $project = $this->project();

        $results = $this->send($this->verifier, [
            $this->scan($project, $this->assets[0]->barcode),
            $this->scan($project, $this->assets[1]->barcode, ['location_id' => 999999]),
            $this->scan($project, $this->assets[2]->barcode, ['condition' => 'wonderful']),
            ['key' => 'short', 'code' => 'x'],
            $this->scan($project, $this->assets[3]->barcode),
        ]);

        $this->assertSame(['recorded', 'rejected', 'rejected', 'rejected', 'recorded'], array_column($results, 'status'));
        $this->assertSame(2, $this->records());
    }

    public function test_the_server_looks_the_code_up_itself(): void
    {
        $project = $this->project();

        $unknown = $this->send($this->verifier, [$this->scan($project, 'NOT-A-CODE')]);
        $this->assertSame('recorded', $unknown[0]['status']);
        $this->assertSame('unregistered', $unknown[0]['outcome']);
        $this->assertSame([DiscrepancyType::Unregistered->value], $unknown[0]['discrepancies']);

        $claimedUnknown = $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['outcome' => 'unregistered'])]);
        $this->assertSame('present', $claimedUnknown[0]['outcome']);

        $missing = $this->send($this->verifier, [$this->scan($project, 'GHOST', ['outcome' => 'not_found'])]);
        $this->assertSame('unknown_asset', $missing[0]['error']);
    }

    public function test_a_code_two_assets_share_is_refused_not_guessed(): void
    {
        $project = $this->project();
        CurrentOrganisation::run($this->team->id, fn () => Asset::query()->whereKey($this->assets[1]->id)->update(['rfid_tag' => $this->assets[0]->barcode]));

        $r = $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode)]);

        $this->assertSame('ambiguous_code', $r[0]['error']);
        $this->assertSame(0, $this->records());
    }

    public function test_every_kind_of_disagreement_becomes_a_typed_discrepancy_and_the_register_stays_as_it_was(): void
    {
        $project = $this->project();
        $other = CurrentOrganisation::run($this->team->id, fn () => Location::query()->create(['code' => 'ANNEX', 'name' => 'Annex', 'depth' => 0]));
        $person = CurrentOrganisation::run($this->team->id, fn () => Custodian::query()->create(['name' => 'Lee Else']));

        $this->send($this->verifier, [
            $this->scan($project, $this->assets[0]->barcode, ['location_id' => $other->id]),
            $this->scan($project, $this->assets[1]->barcode, ['condition' => 'damaged']),
            $this->scan($project, $this->assets[2]->barcode, ['custodian_confirmed' => false, 'custodian_id' => $person->id]),
            $this->scan($project, $this->assets[3]->barcode, ['outcome' => 'not_found']),
        ]);

        $this->assertSame([DiscrepancyType::LocationMismatch->value], $this->types($this->assets[0]->id));
        $this->assertSame([DiscrepancyType::ConditionChange->value], $this->types($this->assets[1]->id));
        $this->assertSame([DiscrepancyType::CustodianMismatch->value], $this->types($this->assets[2]->id));
        $this->assertSame([DiscrepancyType::NotFound->value], $this->types($this->assets[3]->id));

        CurrentOrganisation::run($this->team->id, function () use ($other): void {
            $this->assertSame($this->structure['location']->id, Asset::query()->find($this->assets[0]->id)->location_id);
            $this->assertSame('good', Asset::query()->find($this->assets[1]->id)->condition->value);
            $this->assertSame($this->structure['custodian']->id, Asset::query()->find($this->assets[2]->id)->custodian_id);
            $this->assertNotSame($other->id, Asset::query()->find($this->assets[0]->id)->location_id);
        });
    }

    public function test_a_register_that_moved_on_since_the_download_is_flagged_not_trusted(): void
    {
        $project = $this->project();
        $item = $this->scan($project, $this->assets[0]->barcode, ['baseline' => ['location_id' => 999, 'custodian_id' => $this->structure['custodian']->id, 'condition' => 'good']]);

        $r = $this->send($this->verifier, [$item]);

        $this->assertContains(DiscrepancyType::ChangedSinceDownload->value, $r[0]['discrepancies']);

        $same = $this->send($this->verifier, [$this->scan($project, $this->assets[1]->barcode, ['baseline' => ['location_id' => $this->structure['location']->id, 'custodian_id' => $this->structure['custodian']->id, 'condition' => 'good']])]);
        $this->assertSame([], $same[0]['discrepancies']);
    }

    public function test_an_asset_outside_the_scope_or_already_retired_is_flagged(): void
    {
        $project = $this->project(['location_id' => CurrentOrganisation::run($this->team->id, fn () => Location::query()->create(['code' => 'ELSE', 'name' => 'Elsewhere', 'depth' => 0])->id)], false);
        CurrentOrganisation::run($this->team->id, fn () => Asset::query()->whereKey($this->assets[1]->id)->update(['lifecycle' => 'retired']));
        CurrentOrganisation::run($this->team->id, function () use ($project): void {
            $project->forceFill(['status' => 'active'])->save();
        });

        $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode), $this->scan($project, $this->assets[1]->barcode)]);

        $this->assertContains(DiscrepancyType::OutsideScope->value, $this->types($this->assets[0]->id));
        $this->assertEqualsCanonicalizing([DiscrepancyType::OutsideScope->value, DiscrepancyType::InactiveAssetFound->value], $this->types($this->assets[1]->id));
    }

    public function test_only_an_assigned_verifier_on_a_running_project_may_send(): void
    {
        $project = $this->project(verifiers: [$this->verifier->id]);
        $draft = $this->project(start: false, verifiers: [$this->verifier->id]);

        $notMine = $this->send($this->otherVerifier, [$this->scan($project, $this->assets[0]->barcode)]);
        $notStarted = $this->send($this->verifier, [$this->scan($draft, $this->assets[0]->barcode)]);
        $nobody = $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['project_id' => 987654])]);
        $manager = $this->send($this->manager, [$this->scan($project, $this->assets[0]->barcode)]);

        $this->assertSame('not_assigned', $notMine[0]['error']);
        $this->assertSame('project_not_running', $notStarted[0]['error']);
        $this->assertSame('unknown_project', $nobody[0]['error']);
        $this->assertSame('not_assigned', $manager[0]['error']);
        $this->assertSame(0, $this->records());
    }

    public function test_another_companys_asset_is_just_an_unknown_code(): void
    {
        [$rival] = $this->company('Rival Ltd');
        $rivalStructure = $this->structure($rival, '-R');
        $creator = $this->member($rival, Role::AssetManager);
        $approver = $this->member($rival, Role::AssetManager);
        $theirs = $this->approvedAsset($rival, $creator, $approver, ['description' => 'Theirs', 'barcode' => 'RIVAL-1', 'department_id' => $rivalStructure['department']->id]);

        $project = $this->project();
        $r = $this->send($this->verifier, [$this->scan($project, $theirs->barcode)]);

        $this->assertSame('unregistered', $r[0]['outcome']);
        $this->assertNull($r[0]['asset']);
    }

    public function test_a_batch_is_capped_and_a_long_note_is_refused(): void
    {
        $project = $this->project();
        $items = [];

        for ($i = 0; $i < 205; $i++) {
            $items[] = $this->scan($project, 'MISSING-'.$i);
        }

        $this->assertCount(VerificationSync::MAX_ITEMS, $this->send($this->verifier, $items));

        $long = $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode, ['notes' => str_repeat('x', 501)])]);
        $this->assertSame('invalid', $long[0]['error']);
    }

    public function test_a_scan_with_an_implausible_time_is_rejected_and_control_characters_are_stripped(): void
    {
        $project = $this->project();
        $code = $this->assets[0]->barcode;

        $future = $this->send($this->verifier, [$this->scan($project, $code, ['verified_at' => now()->addDays(40)->toIso8601String()])]);
        $past = $this->send($this->verifier, [$this->scan($project, $code, ['verified_at' => now()->subYears(5)->toIso8601String()])]);
        $this->assertSame('rejected', $future[0]['status']);
        $this->assertSame('rejected', $past[0]['status']);
        $this->assertSame(0, $this->records());

        // A phone's clock a little ahead is allowed, and a NUL byte or other control character never reaches the record.
        $ok = $this->send($this->verifier, [$this->scan($project, "\0".$code."\x07", ['verified_at' => now()->addHours(2)->toIso8601String(), 'notes' => "fine\0 note"])]);
        $this->assertSame('recorded', $ok[0]['status']);
        $record = CurrentOrganisation::run($this->team->id, fn () => VerificationRecord::query()->firstOrFail());
        $this->assertSame($code, $record->scanned_code);
        $this->assertSame('fine note', $record->notes);
    }
}
