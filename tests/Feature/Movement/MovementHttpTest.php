<?php

namespace Tests\Feature\Movement;

use App\Enums\MovementStatus;
use App\Enums\Role;
use App\Models\Movement;
use App\Models\RegisterDocument;
use App\Services\Media\RegisterDocuments;
use App\Services\Movement\Movements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

/** The pages and the whole flow through the forms, who may open what, the documents, the export, and that one company never reaches another's movement. */
class MovementHttpTest extends TestCase
{
    use BuildsLife;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpLife();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownLife();
        parent::tearDown();
    }

    public function test_the_whole_flow_through_the_forms(): void
    {
        $asset = $this->inService();

        $this->actingAs($this->requester)->post('/movements', [
            'assets' => strtolower($asset->asset_number), 'to_location_id' => $this->other['location']->id, 'reason' => 'To the depot', 'planned_on' => now()->toDateString(),
        ])->assertRedirect();

        $movement = $this->in(fn () => Movement::query()->firstOrFail());
        $this->actingAs($this->requester)->get('/movements/'.$movement->id)->assertOk()->assertSee($movement->reference)->assertSee('someone else has to approve it');
        $this->actingAs($this->requester)->post('/movements/'.$movement->id.'/decide', ['decision' => 'approve'])->assertSessionHasErrors('movement');
        $this->assertSame(MovementStatus::Requested, $movement->fresh()->status);

        $this->actingAs($this->approver)->post('/movements/'.$movement->id.'/decide', ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($this->requester)->post('/movements/'.$movement->id.'/dispatch', ['expected_arrival_on' => now()->addDay()->toDateString()])->assertRedirect();
        $this->actingAs($this->receiver)->post('/movements/'.$movement->id.'/scan', ['code' => $asset->asset_number])->assertRedirect();
        $this->actingAs($this->receiver)->post('/movements/'.$movement->id.'/complete')->assertRedirect();

        $this->assertSame(MovementStatus::Completed, $movement->fresh()->status);
        $this->assertSame($this->other['location']->id, $asset->fresh()->location_id);
        $this->actingAs($this->auditor)->get('/movements/'.$movement->id)->assertOk()->assertSee('Applied');
        $this->actingAs($this->auditor)->get('/assets/'.$asset->id)->assertOk()->assertSee($movement->reference);
    }

    public function test_the_list_and_its_filters(): void
    {
        $asset = $this->inService();
        $this->in(fn () => app(Movements::class)->request($this->requester, [$asset->id], ['location_id' => $this->other['location']->id], 'To the depot', now()->toDateString()));

        $this->actingAs($this->approver)->get('/movements')->assertOk()->assertSee('MV-000001');
        $this->actingAs($this->approver)->get('/movements?status=completed')->assertOk()->assertDontSee('MV-000001')->assertSee('No movement matches');
        $this->actingAs($this->approver)->get('/movements?q='.urlencode($asset->asset_number))->assertOk()->assertSee('MV-000001');
        $this->actingAs($this->approver)->get('/movements?q=%25')->assertOk()->assertSee('No movement matches');
        $this->actingAs($this->approver)->get('/movements?status=nonsense&overdue=banana')->assertOk();
    }

    public function test_unknown_assets_are_named_and_a_problem_asset_is_explained(): void
    {
        $asset = $this->inService();

        $this->actingAs($this->requester)->post('/movements', ['assets' => $asset->asset_number.' NOPE-1', 'to_location_id' => $this->other['location']->id, 'reason' => 'x', 'planned_on' => now()->toDateString()])
            ->assertSessionHasErrors('assets');
        $this->actingAs($this->requester)->post('/movements', ['assets' => $asset->asset_number, 'to_location_id' => $this->structure['location']->id, 'reason' => 'x', 'planned_on' => now()->toDateString()])
            ->assertSessionHasErrors(['assets', 'problems']);
        $this->assertSame(0, $this->in(fn () => Movement::query()->count()));
    }

    public function test_who_may_open_what(): void
    {
        $asset = $this->inService();
        $movement = $this->in(fn () => app(Movements::class)->request($this->requester, [$asset->id], ['location_id' => $this->other['location']->id], 'To the depot', now()->toDateString()));
        $stranger = $this->member($this->team, Role::Executive);

        $this->actingAs($stranger)->get('/movements')->assertOk();
        $this->actingAs($stranger)->get('/movements/new')->assertForbidden();
        $this->actingAs($stranger)->post('/movements')->assertForbidden();
        $this->actingAs($stranger)->post('/movements/'.$movement->id.'/decide')->assertForbidden();
        $this->actingAs($stranger)->post('/movements/'.$movement->id.'/scan')->assertForbidden();
        $this->actingAs($stranger)->get('/movements-export')->assertForbidden();
        $this->actingAs($this->finance)->get('/movements/new')->assertForbidden();
        $this->actingAs($this->auditor)->get('/movements-export')->assertOk();
        $this->actingAs($this->requester)->get('/movements/new?asset[]='.$asset->id)->assertOk()->assertSee($asset->asset_number);
    }

    public function test_another_company_never_reaches_a_movement_or_its_document(): void
    {
        [$team2] = $this->company('Other Ltd');
        $outsider = $this->member($team2, Role::SystemAdministrator);
        $asset = $this->inService();
        $movement = $this->in(fn () => app(Movements::class)->request($this->requester, [$asset->id], ['location_id' => $this->other['location']->id], 'To the depot', now()->toDateString()));
        $document = $this->in(fn () => app(RegisterDocuments::class)->store($this->requester, 'movement', $movement, UploadedFile::fake()->createWithContent('way.pdf', "%PDF-1.4\n%%EOF\n")));

        $this->actingAs($outsider)->get('/movements/'.$movement->id)->assertNotFound();
        $this->actingAs($outsider)->get('/movements/documents/'.$document->id)->assertNotFound();
        $this->actingAs($outsider)->post('/movements/'.$movement->id.'/decide', ['decision' => 'approve'])->assertNotFound();
        $this->actingAs($outsider)->get('/movements')->assertOk()->assertDontSee($movement->reference);
        $this->actingAs($outsider)->get('/movements-export')->assertOk()->assertDontSee($asset->asset_number);
    }

    public function test_documents_are_checked_stored_privately_and_downloaded_as_attachments(): void
    {
        $asset = $this->inService();
        $movement = $this->in(fn () => app(Movements::class)->request($this->requester, [$asset->id], ['location_id' => $this->other['location']->id], 'To the depot', now()->toDateString()));

        $this->actingAs($this->requester)->post('/movements/'.$movement->id.'/documents', ['document' => UploadedFile::fake()->createWithContent('evil.pdf', '<html><script>alert(1)</script></html>')])->assertSessionHasErrors('document');
        $this->actingAs($this->requester)->post('/movements/'.$movement->id.'/documents', ['document' => UploadedFile::fake()->createWithContent('waybill.pdf', "%PDF-1.4\n%%EOF\n")])->assertRedirect();
        $this->actingAs($this->requester)->post('/movements/'.$movement->id.'/documents', ['document' => UploadedFile::fake()->createWithContent('waybill.pdf', "%PDF-1.4\n%%EOF\n")])->assertRedirect();

        $this->assertSame(1, $this->in(fn () => RegisterDocument::query()->count()), 'the same file is kept once');
        $document = $this->in(fn () => RegisterDocument::query()->firstOrFail());
        Storage::disk('local')->assertExists($document->path);

        $response = $this->actingAs($this->auditor)->get('/movements/documents/'.$document->id)->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }

    public function test_the_export_defuses_formulas(): void
    {
        $asset = $this->inService(['description' => '=HYPERLINK("http://example.test")']);
        $this->in(fn () => app(Movements::class)->request($this->requester, [$asset->id], ['location_id' => $this->other['location']->id], '+cmd|calc', now()->toDateString()));

        $csv = $this->actingAs($this->auditor)->get('/movements-export')->assertOk()->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }
}
