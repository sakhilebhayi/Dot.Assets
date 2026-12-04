<?php

namespace Tests\Feature\Acceptance;

use App\Enums\ImportKind;
use App\Enums\ImportStatus;
use App\Models\Asset;
use App\Services\Access\AccessResolver;
use App\Services\Import\ImportRunner;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** Scenario 2 (import the register) at its approval step, through the web routes: the person who submitted it is turned away, a second person decides (EA review F3). */
class HttpImportScenarioTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImports();
    }

    protected function tearDown(): void
    {
        $this->tearDownImports();
        parent::tearDown();
    }

    public function test_the_person_who_submitted_an_import_cannot_approve_it_on_the_page_and_a_second_person_can(): void
    {
        $batch = $this->checked($this->uploadedFixture('assets-valid.csv'), ImportKind::AssetRegister, $this->validMapping());
        CurrentOrganisation::run($this->team->id, fn () => app(ImportRunner::class)->submit($this->uploader, $batch->refresh()));
        $before = CurrentOrganisation::run($this->team->id, fn () => Asset::query()->notArchived()->count());

        app('auth')->forgetGuards();
        app(AccessResolver::class)->flush();
        $this->actingAs($this->uploader)->post(route('imports.decide', $batch), ['decision' => 'approve'])->assertSessionHasErrors('decision');
        $this->assertSame(ImportStatus::AwaitingApproval, $batch->fresh()->status);
        $this->assertSame($before, CurrentOrganisation::run($this->team->id, fn () => Asset::query()->notArchived()->count()), 'nothing was imported');

        app('auth')->forgetGuards();
        app(AccessResolver::class)->flush();
        $this->actingAs($this->approver)->post(route('imports.decide', $batch), ['decision' => 'approve', 'note' => 'Reviewed'])->assertRedirect(route('imports.show', $batch));
        $this->assertGreaterThan($before, CurrentOrganisation::run($this->team->id, fn () => Asset::query()->notArchived()->count()), 'the second person approved and the rows became assets');
    }
}
