<?php

namespace Tests\Feature\Disposal;

use App\Enums\AssetLifecycle;
use App\Enums\DisposalMethod;
use App\Enums\DisposalStatus;
use App\Enums\Role;
use App\Models\Disposal;
use App\Models\RegisterDocument;
use App\Services\Disposal\Disposals;
use App\Services\Media\RegisterDocuments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLife;
use Tests\TestCase;

class DisposalHttpTest extends TestCase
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

    public function test_the_whole_chain_through_the_forms(): void
    {
        $asset = $this->inService(['current_value_cents' => 200000]);

        $this->actingAs($this->requester)->post('/disposals', [
            'asset' => $asset->asset_number, 'method' => 'sale', 'reason' => 'Replaced', 'disposal_on' => now()->toDateString(), 'proceeds' => '1 000,00', 'recipient' => 'Buyer Ltd',
        ])->assertRedirect();
        $disposal = $this->in(fn () => Disposal::query()->firstOrFail());

        $this->actingAs($this->requester)->get('/disposals/'.$disposal->id)->assertOk()->assertSee('Waiting for approval');
        $this->actingAs($this->requester)->post('/disposals/'.$disposal->id.'/decide-asset', ['decision' => 'approve'])->assertSessionHasErrors('disposal');
        $this->actingAs($this->finance)->post('/disposals/'.$disposal->id.'/decide-asset', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->approver)->post('/disposals/'.$disposal->id.'/decide-asset', ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($this->approver)->post('/disposals/'.$disposal->id.'/decide-finance', ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->finance)->post('/disposals/'.$disposal->id.'/decide-finance', ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($this->finance)->post('/disposals/'.$disposal->id.'/complete')->assertForbidden();
        $this->actingAs($this->receiver)->post('/disposals/'.$disposal->id.'/complete')->assertRedirect();

        $this->assertSame(DisposalStatus::Completed, $disposal->fresh()->status);
        $this->assertSame(AssetLifecycle::Disposed, $asset->fresh()->lifecycle);
        $this->actingAs($this->auditor)->get('/disposals/'.$disposal->id)->assertOk()->assertSee('Gain or loss')->assertSee('-R');
        $this->actingAs($this->auditor)->get('/disposals')->assertOk()->assertSee('DS-000001')->assertSee('Carried out');
    }

    public function test_the_form_explains_what_is_wrong(): void
    {
        $asset = $this->inService();
        $base = ['asset' => $asset->asset_number, 'method' => 'sale', 'reason' => 'x', 'disposal_on' => now()->toDateString(), 'recipient' => 'Buyer'];

        $this->actingAs($this->requester)->post('/disposals', ['asset' => 'NOPE-1'] + $base)->assertSessionHasErrors('asset');
        $this->actingAs($this->requester)->post('/disposals', ['proceeds' => 'abc'] + $base)->assertSessionHasErrors('proceeds');
        $this->actingAs($this->requester)->post('/disposals', ['method' => 'nonsense'] + $base)->assertSessionHasErrors('method');
        $this->actingAs($this->requester)->post('/disposals', ['proceeds' => '10', 'method' => 'scrap'] + $base)->assertSessionHasErrors('asset');
        $this->actingAs($this->requester)->get('/disposals/new?asset='.$asset->id)->assertOk()->assertSee($asset->asset_number);
        $this->assertSame(0, $this->in(fn () => Disposal::query()->count()));
    }

    public function test_who_may_open_what_and_the_list_filters(): void
    {
        $asset = $this->inService();
        $disposal = $this->in(fn () => app(Disposals::class)->request($this->requester, $asset, DisposalMethod::Scrap, 'Beyond repair', now()->toDateString()));
        $executive = $this->member($this->team, Role::Executive);

        $this->actingAs($executive)->get('/disposals')->assertOk()->assertSee('DS-000001');
        $this->actingAs($executive)->get('/disposals/new')->assertForbidden();
        $this->actingAs($executive)->post('/disposals/'.$disposal->id.'/cancel', ['note' => 'x'])->assertForbidden();
        $this->actingAs($executive)->get('/disposals-export')->assertForbidden();
        $this->actingAs($this->finance)->get('/disposals/new')->assertForbidden();
        $this->actingAs($this->auditor)->get('/disposals?status=completed')->assertOk()->assertSee('No disposal matches');
        $this->actingAs($this->auditor)->get('/disposals?method=scrap&q='.urlencode($asset->asset_number))->assertOk()->assertSee('DS-000001');
        $this->actingAs($this->auditor)->get('/disposals?status=nonsense&method=nonsense')->assertOk();
    }

    public function test_another_company_never_reaches_a_disposal_or_its_document(): void
    {
        [$team2] = $this->company('Other Ltd');
        $outsider = $this->member($team2, Role::SystemAdministrator);
        $asset = $this->inService();
        $disposal = $this->in(fn () => app(Disposals::class)->request($this->requester, $asset, DisposalMethod::Scrap, 'Beyond repair', now()->toDateString()));
        $document = $this->in(fn () => app(RegisterDocuments::class)->store($this->requester, 'disposal', $disposal, UploadedFile::fake()->createWithContent('q.pdf', "%PDF-1.4\n%%EOF\n")));

        $this->actingAs($outsider)->get('/disposals/'.$disposal->id)->assertNotFound();
        $this->actingAs($outsider)->get('/disposals/documents/'.$document->id)->assertNotFound();
        $this->actingAs($outsider)->post('/disposals/'.$disposal->id.'/decide-asset', ['decision' => 'approve'])->assertNotFound();
        $this->actingAs($outsider)->get('/disposals')->assertOk()->assertDontSee('DS-000001');
        $this->actingAs($outsider)->get('/disposals-export')->assertOk()->assertDontSee($asset->asset_number);
    }

    public function test_a_document_can_be_attached_and_is_downloaded_as_an_attachment(): void
    {
        $asset = $this->inService();
        $disposal = $this->in(fn () => app(Disposals::class)->request($this->requester, $asset, DisposalMethod::Scrap, 'Beyond repair', now()->toDateString()));

        $this->actingAs($this->requester)->post('/disposals/'.$disposal->id.'/documents', ['document' => UploadedFile::fake()->createWithContent('quote.pdf', "%PDF-1.4\n%%EOF\n")])->assertRedirect();
        $document = $this->in(fn () => RegisterDocument::query()->firstOrFail());

        $response = $this->actingAs($this->approver)->get('/disposals/documents/'.$document->id)->assertOk();
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->actingAs($this->requester)->post('/disposals/'.$disposal->id.'/documents', ['document' => UploadedFile::fake()->createWithContent('x.pdf', 'plain text')])->assertSessionHasErrors('document');
    }

    public function test_the_export_defuses_formulas_and_signs_the_gain_or_loss(): void
    {
        $asset = $this->inService(['description' => '=cmd', 'current_value_cents' => 100000]);
        $disposal = $this->in(fn () => app(Disposals::class)->request($this->requester, $asset, DisposalMethod::Sale, '@sum', now()->toDateString(), '400', '=bad'));
        $this->in(fn () => app(Disposals::class)->decideAsset($this->approver, $disposal, true));
        $this->in(fn () => app(Disposals::class)->decideFinance($this->finance, $disposal->refresh(), true));
        $this->in(fn () => app(Disposals::class)->complete($this->receiver, $disposal->refresh()));

        $csv = $this->actingAs($this->auditor)->get('/disposals-export')->assertOk()->streamedContent();

        $this->assertStringContainsString("'=cmd", $csv);
        $this->assertStringContainsString("'=bad", $csv);
        $this->assertStringContainsString("'@sum", $csv);
        $this->assertStringContainsString(',-600.00,', $csv, 'proceeds 400 against a carrying value of 1 000: a loss of 600');
    }

    public function test_the_asset_page_offers_dispose_only_to_those_who_may_and_names_the_disposal(): void
    {
        $asset = $this->inService();

        $this->actingAs($this->requester)->get('/assets/'.$asset->id)->assertOk()->assertSee('Dispose')->assertSee('Move')->assertSee('Assess');
        $this->actingAs($this->auditor)->get('/assets/'.$asset->id)->assertOk()->assertDontSee('/disposals/new')->assertDontSee('/movements/new');
    }
}
