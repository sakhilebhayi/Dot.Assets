<?php

namespace Tests\Feature\Documents;

use App\Models\RegisterDocument;
use App\Models\VerificationRecord;
use App\Services\Documents\Documents;
use App\Services\Documents\DocumentSubjects;
use App\Services\Search\GlobalSearch;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsReconciliation;
use Tests\TestCase;

/** Search by case number and verification project, and documents on a reconciliation case and a verification record. */
class ReconciliationAndVerificationTest extends TestCase
{
    use BuildsReconciliation;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpReconciliation();
    }

    protected function tearDown(): void
    {
        $this->tearDownReconciliation();
        parent::tearDown();
    }

    private function in(callable $do): mixed
    {
        return CurrentOrganisation::run($this->team->id, $do);
    }

    public function test_a_case_is_found_by_its_number_in_any_spelling_and_takes_a_document(): void
    {
        $this->asset('W-1');
        $this->financialRegister([['W-1', 10000, 8000, 'Asset W-1', '2024-06-01', '', 'CC1', 'no'], ['F-1', 100, 100, 'Finance only', '2024-06-01', '', 'CC1', 'no']]);
        $case = $this->caseOf($this->reconcile(), 'missing_in_register');

        foreach ([$case->reference(), strtolower($case->reference()), str_pad((string) $case->number, 4, '0', STR_PAD_LEFT), 'EX'.$case->number] as $term) {
            $groups = $this->in(fn () => app(GlobalSearch::class)->run($this->uploader, $term));
            $this->assertContains('exceptions', array_column($groups, 'key'), $term);
        }

        $found = $this->in(fn () => DocumentSubjects::lookup('reconciliation_exception', strtolower($case->reference())));
        $this->assertSame($case->id, $found->id);

        $doc = $this->in(fn () => app(Documents::class)->attach($this->uploader, 'reconciliation_exception', $case, UploadedFile::fake()->createWithContent('proof.pdf', "%PDF-1.4\nproof"), 'Bank proof', 'evidence'));
        $this->actingAs($this->uploader)->get(route('reconciliation.cases.show', $case))->assertOk()->assertSee('Bank proof');
        $this->actingAs($this->uploader)->get(route('documents.show', $doc))->assertOk()->assertSee($case->reference());
        $this->actingAs($this->uploader)->get(route('search.index', ['q' => 'bank proof']))->assertOk()->assertSee('Documents')->assertSee('Bank proof');
    }

    public function test_a_verification_project_is_found_by_name_and_a_record_takes_a_document(): void
    {
        $this->asset('W-1');
        $project = $this->verified(['W-1' => 'present']);
        $record = $this->in(fn () => VerificationRecord::query()->firstOrFail());

        $groups = $this->in(fn () => app(GlobalSearch::class)->run($this->admin, substr($project->name, 0, 6)));
        $this->assertContains('verification', array_column($groups, 'key'));

        $doc = $this->in(fn () => app(Documents::class)->attach($this->admin, 'verification_record', $record, UploadedFile::fake()->createWithContent('damage.pdf', "%PDF-1.4\ndamage"), 'Damage report', 'report'));
        $this->assertSame('VR-'.$record->id, DocumentSubjects::reference('verification_record', $record));
        $this->assertSame($record->id, $this->in(fn () => DocumentSubjects::lookup('verification_record', 'vr-'.$record->id))->id);
        $this->actingAs($this->admin)->get(route('documents.show', $doc))->assertOk()->assertSee('VR-'.$record->id);
        $this->assertSame(1, $this->in(fn () => RegisterDocument::query()->count()));
    }
}
