<?php

namespace Tests\Feature\Documents;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\RegisterDocument;
use App\Models\RoleAssignment;
use App\Models\SlaContract;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\DocumentRefused;
use App\Services\Documents\Documents;
use App\Services\Documents\DocumentSubjects;
use App\Services\Governance\Contracts;
use App\Services\Operations\Retention;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsGovernance;
use Tests\TestCase;
use ZipArchive;

/** The document library (P10, spec section 42): what may be attached, versions, who sees what, the signed download, removal and retention. */
class DocumentLibraryTest extends TestCase
{
    use BuildsGovernance;
    use RefreshDatabase;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpGovernance();
        $this->asset = $this->asset('Core switch');
    }

    protected function tearDown(): void
    {
        $this->tearDownGovernance();
        parent::tearDown();
    }

    private function docs(): Documents
    {
        return app(Documents::class);
    }

    private function pdf(string $marker = 'one'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('Service agreement.pdf', "%PDF-1.4\n% {$marker}\n%%EOF");
    }

    /** @param  array<string, string>  $parts */
    private function zip(string $name, array $parts): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($parts as $part => $body) {
            $zip->addFromString($part, $body);
        }

        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    private function docx(array $extra = [], string $types = '<Types/>'): UploadedFile
    {
        return $this->zip('minutes.docx', ['[Content_Types].xml' => $types, 'word/document.xml' => '<w:document/>'] + $extra);
    }

    private function xlsx(): UploadedFile
    {
        return $this->zip('budget.xlsx', ['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<workbook/>']);
    }

    private function attach(?UploadedFile $file = null, array $args = []): RegisterDocument
    {
        return $this->inOrg(fn () => $this->docs()->attach($this->admin, 'asset', $this->asset, $file ?? $this->pdf(), $args['title'] ?? 'Service agreement', $args['category'] ?? 'contract', $args['notes'] ?? null));
    }

    private function contract(): SlaContract
    {
        return $this->inOrg(fn () => app(Contracts::class)->create($this->admin, ['vendor' => 'Fixit Ltd', 'title' => 'Hardware support', 'starts_on' => '2026-01-01', 'ends_on' => '2027-01-01', 'renewal_notice_days' => 60, 'monthly_fee' => '100']));
    }

    public function test_a_pdf_is_kept_as_sent_with_its_title_category_and_an_audit_entry(): void
    {
        $doc = $this->attach(null, ['notes' => 'Signed copy']);

        $this->assertSame('application/pdf', $doc->mime);
        $this->assertSame(1, $doc->version);
        $this->assertSame('contract', $doc->category);
        $this->assertSame('Service agreement', $doc->title);
        Storage::disk('local')->assertExists($doc->path);
        $this->assertStringStartsWith('%PDF-', (string) Storage::disk('local')->get($doc->path));
        $entry = $this->inOrg(fn () => AuditEntry::query()->where('action', 'document.added')->firstOrFail());
        $this->assertSame('asset', $entry->subject_type);
        $this->assertSame((int) $this->asset->id, (int) $entry->subject_id);
    }

    public function test_word_and_excel_files_are_accepted_by_their_content_not_their_name(): void
    {
        $word = $this->attach($this->docx(), ['title' => 'Minutes']);
        $excel = $this->attach($this->xlsx(), ['title' => 'Budget']);

        $this->assertSame(DocumentFiles::WORD, $word->mime);
        $this->assertStringEndsWith('.docx', $word->path);
        $this->assertSame(DocumentFiles::EXCEL, $excel->mime);
        $this->assertStringEndsWith('.xlsx', $excel->path);
    }

    public function test_a_picture_is_re_encoded_without_its_metadata(): void
    {
        $doc = $this->attach(UploadedFile::fake()->image('site.png', 40, 30), ['title' => 'Site photo', 'category' => 'evidence']);

        $this->assertSame('image/jpeg', $doc->mime);
        $this->assertStringEndsWith('.jpg', $doc->path);
    }

    public function test_files_that_are_not_a_document_a_macro_or_an_old_binary_format_are_refused(): void
    {
        $bad = [
            'text' => UploadedFile::fake()->createWithContent('notes.pdf', 'plain text pretending'),
            'script' => UploadedFile::fake()->createWithContent('run.pdf', '<?php echo 1;'),
            'old word' => UploadedFile::fake()->createWithContent('old.doc', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 64)),
            'macro parts' => $this->docx(['word/vbaProject.bin' => 'x']),
            'macro type' => $this->docx([], '<Types><Override ContentType="application/vnd.ms-word.document.macroEnabled.12"/></Types>'),
            'embedded program' => $this->docx(['word/embeddings/tool.exe' => 'MZ']),
            'path trick' => $this->docx(['../evil.txt' => 'x']),
            'not office' => $this->zip('a.docx', ['readme.txt' => 'hi']),
            'pdf with a script' => UploadedFile::fake()->createWithContent('s.pdf', "%PDF-1.4\n1 0 obj<</S/JavaScript/JS(app.alert(1))>>endobj\n%%EOF"),
            'pdf with a launch action' => UploadedFile::fake()->createWithContent('l.pdf', "%PDF-1.4\n1 0 obj<</S/Launch/F(cmd.exe)>>endobj\n%%EOF"),
            'pdf with a hidden file' => UploadedFile::fake()->createWithContent('e.pdf', "%PDF-1.4\n1 0 obj<</Type/EmbeddedFile>>endobj\n%%EOF"),
            'pdf with the script name written in escapes' => UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n1 0 obj<</S/Java#53cript>>endobj\n%%EOF"),
            'presentation' => $this->zip('a.pptx', ['[Content_Types].xml' => '<Types/>', 'ppt/presentation.xml' => '<p/>']),
        ];

        foreach ($bad as $label => $file) {
            try {
                $this->attach($file);
                $this->fail("{$label} was accepted");
            } catch (DocumentRefused) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, $this->inOrg(fn () => RegisterDocument::query()->count()));
    }

    public function test_a_zip_that_unpacks_past_the_cap_is_refused(): void
    {
        // 220 MB of zeros compresses to about 200 KB; the cap on what a Word or Excel file may unpack to is 200 MB. (The real-bytes count in DocumentFiles backs up
        // the declared sizes for a zip whose headers lie; building such a zip by hand is not attempted here.)
        $file = $this->docx(['word/media/big.bin' => str_repeat("\0", 220 * 1024 * 1024)]);

        $this->expectException(DocumentRefused::class);
        $this->expectExceptionMessage('unpacks to far more');
        $this->attach($file);
    }

    public function test_the_same_file_twice_is_refused_and_a_thing_holds_a_limited_number(): void
    {
        $this->attach($this->pdf('same'));

        $this->expectException(DocumentRefused::class);
        $this->expectExceptionMessage('already attached');
        $this->attach($this->pdf('same'));
    }

    public function test_at_most_twenty_five_current_documents_per_thing(): void
    {
        for ($i = 1; $i <= Documents::MAX_CURRENT_PER_SUBJECT; $i++) {
            $this->attach($this->pdf('doc'.$i), ['title' => 'Doc '.$i]);
        }

        $this->expectException(DocumentRefused::class);
        $this->attach($this->pdf('one more'));
    }

    public function test_a_new_version_keeps_the_old_ones_and_only_the_newest_is_current(): void
    {
        $v1 = $this->attach($this->pdf('first'));
        $v2 = $this->inOrg(fn () => $this->docs()->newVersion($this->admin, $v1, $this->pdf('second'), 'Corrected clause 4'));
        $v3 = $this->inOrg(fn () => $this->docs()->newVersion($this->admin, $v2, $this->pdf('third')));

        $this->assertSame([1, 2, 3], [$v1->version, $v2->version, (int) $v3->version]);
        $this->assertSame($v1->document_key ?? $v2->document_key, $v2->document_key);
        $this->assertSame([$v3->id], $this->inOrg(fn () => $this->docs()->current('asset', $this->asset->id)->pluck('id')->all()));
        $this->assertSame([3, 2, 1], $this->inOrg(fn () => $this->docs()->versions($v1->fresh())->pluck('version')->map(fn ($v) => (int) $v)->all()));
        Storage::disk('local')->assertExists($v1->path);

        // An old version cannot be superseded again.
        $this->expectException(DocumentRefused::class);
        $this->inOrg(fn () => $this->docs()->newVersion($this->admin, $v1->fresh(), $this->pdf('fourth')));
    }

    public function test_removing_hides_every_version_with_a_reason_and_keeps_the_files(): void
    {
        $v1 = $this->attach($this->pdf('first'));
        $v2 = $this->inOrg(fn () => $this->docs()->newVersion($this->admin, $v1, $this->pdf('second')));

        try {
            $this->inOrg(fn () => $this->docs()->remove($this->admin, $v2, ' '));
            $this->fail('a reason is needed');
        } catch (DocumentRefused) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(2, $this->inOrg(fn () => $this->docs()->remove($this->admin, $v2, 'Sent in error')));
        $this->assertSame(0, $this->inOrg(fn () => $this->docs()->current('asset', $this->asset->id)->count()));
        Storage::disk('local')->assertExists($v1->path);
        Storage::disk('local')->assertExists($v2->path);
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'document.removed')->where('reason', 'Sent in error')->exists()));

        // The exact file cannot simply be sent again while the removed copy is kept.
        $this->expectException(DocumentRefused::class);
        $this->attach($this->pdf('second'));
    }

    public function test_retention_keeps_removed_documents_for_ever_until_a_period_is_set(): void
    {
        $doc = $this->attach($this->pdf('gone'));
        $other = $this->attach($this->pdf('stays'));
        $this->inOrg(fn () => $this->docs()->remove($this->admin, $doc, 'Not needed'));
        RegisterDocument::query()->forOrganisation($this->team->id)->whereKey($doc->id)->update(['removed_at' => now()->subDays(90)]);
        $retention = app(Retention::class);

        $this->assertSame(0, $retention->prune($this->team->id, true)['removed_documents']);
        Storage::disk('local')->assertExists($doc->path);

        $retention->set($this->team->id, 'removed_documents', 30);
        $this->assertSame(1, $retention->prune($this->team->id, false)['removed_documents']);
        Storage::disk('local')->assertExists($doc->path);

        $this->assertSame(1, $retention->prune($this->team->id, true)['removed_documents']);
        Storage::disk('local')->assertMissing($doc->path);
        Storage::disk('local')->assertExists($other->path);
        $this->assertSame(0, RegisterDocument::query()->forOrganisation($this->team->id)->whereKey($doc->id)->count());
    }

    public function test_the_page_makes_a_signed_link_that_opens_the_file_as_an_attachment(): void
    {
        $doc = $this->attach();

        $page = $this->actingAs($this->admin)->get(route('documents.show', $doc))->assertOk()->assertSee('Service agreement')->assertSee('Download this version');
        preg_match('#href="([^"]*/documents/'.$doc->id.'/file[^"]*)"#', $page->getContent(), $m);
        $link = html_entity_decode($m[1] ?? '');
        $this->assertStringContainsString('signature=', $link);

        $this->actingAs($this->admin)->get(route('documents.file', $doc))->assertForbidden();
        $response = $this->actingAs($this->admin)->get($link)->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'document.downloaded')->exists()));

        // The link is not a public link: someone who is not signed in is sent to sign in.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get($link)->assertRedirect();

        // And it stops working after ten minutes.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
        Carbon::setTestNow(CarbonImmutable::now());
        $this->actingAs($this->admin)->get($link)->assertForbidden();
    }

    public function test_a_document_is_only_as_visible_as_the_thing_it_belongs_to(): void
    {
        $doc = $this->attach();
        $structure = $this->structure($this->team, 'X');
        $confined = $this->member($this->team, Role::DepartmentManager, $structure['department']->id);
        $assetManager = $this->assetManager;

        $this->actingAs($assetManager)->get(route('documents.show', $doc))->assertOk();
        $this->actingAs($confined)->get(route('documents.show', $doc))->assertForbidden();
        $this->actingAs($confined)->get(route('documents.index'))->assertOk()->assertDontSee('Service agreement');
        // A service engineer holds no register permission at all.
        $this->actingAs($this->engineer)->get(route('documents.show', $doc))->assertForbidden();
        $this->actingAs($this->assetManager)->get(route('documents.index'))->assertOk()->assertSee('Service agreement')->assertSee($this->asset->asset_number);
    }

    public function test_another_company_never_sees_a_document(): void
    {
        $doc = $this->attach();
        [$team2, $owner2] = $this->company('Globex');
        CurrentOrganisation::run($team2->id, fn () => RoleAssignment::query()->create(['user_id' => $owner2->id, 'role' => Role::SystemAdministrator]));

        $this->actingAs($owner2->fresh())->get(route('documents.show', $doc))->assertNotFound();
        $this->actingAs($owner2->fresh())->get(route('documents.index'))->assertOk()->assertDontSee('Service agreement');
    }

    public function test_uploading_removing_and_versions_through_the_pages(): void
    {
        $this->actingAs($this->assetManager)->post(route('documents.store'), ['type' => 'asset', 'reference' => $this->asset->asset_number, 'title' => 'Warranty', 'category' => 'certificate', 'file' => $this->pdf('w')])->assertRedirect();
        $doc = $this->inOrg(fn () => RegisterDocument::query()->firstOrFail());
        $this->assertSame('Warranty', $doc->title);

        $this->actingAs($this->assetManager)->post(route('documents.version', $doc), ['file' => $this->pdf('w2'), 'notes' => 'Renewed'])->assertRedirect();
        $this->assertSame(2, $this->inOrg(fn () => RegisterDocument::query()->max('version')));

        $this->actingAs($this->assetManager)->post(route('documents.store'), ['type' => 'asset', 'reference' => 'NO-SUCH', 'file' => $this->pdf('x')])->assertSessionHasErrors('documents');
        $this->actingAs($this->assetManager)->post(route('documents.store'), ['type' => 'bogus', 'reference' => 'A', 'file' => $this->pdf('y')])->assertSessionHasErrors('documents');
        $this->actingAs($this->assetManager)->post(route('documents.store'), ['type' => 'asset', 'reference' => $this->asset->asset_number, 'file' => UploadedFile::fake()->createWithContent('a.pdf', 'text only')])->assertSessionHasErrors('documents');

        $current = $this->inOrg(fn () => RegisterDocument::query()->whereNull('superseded_at')->firstOrFail());
        $this->actingAs($this->assetManager)->post(route('documents.remove', $current), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->assetManager)->post(route('documents.remove', $current), ['reason' => 'Duplicate'])->assertRedirect(route('documents.index'));
        $this->assertSame(0, $this->inOrg(fn () => $this->docs()->current('asset', $this->asset->id)->count()));
    }

    public function test_who_may_upload_and_who_may_remove(): void
    {
        $doc = $this->attach();

        // A read-only person and an auditor may look but not add; the desk may add and remove for what it can see.
        foreach ([$this->requester, $this->auditor, $this->executive] as $who) {
            $this->actingAs($who)->post(route('documents.store'), ['type' => 'asset', 'reference' => $this->asset->asset_number, 'file' => $this->pdf('z')])->assertForbidden();
            $this->actingAs($who)->post(route('documents.remove', $doc), ['reason' => 'x'])->assertForbidden();
        }

        $this->actingAs($this->financeManager)->post(route('documents.remove', $doc), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($this->requester)->get(route('documents.index'))->assertOk();
    }

    public function test_a_contract_takes_documents_and_its_page_lists_them(): void
    {
        $contract = $this->contract();
        $this->inOrg(fn () => $this->docs()->attach($this->admin, 'contract', $contract, $this->pdf('c'), 'Signed contract', 'contract'));

        $this->actingAs($this->admin)->get(route('contracts.show', $contract))->assertOk()->assertSee('Documents (1)')->assertSee('Signed contract');
        $this->actingAs($this->admin)->get(route('assets.show', $this->asset))->assertOk()->assertSee('Documents (0)');
        $this->actingAs($this->admin)->get(route('documents.index', ['type' => 'contract']))->assertOk()->assertSee('Signed contract')->assertSee($contract->reference);
        $this->actingAs($this->admin)->get(route('documents.index', ['type' => 'asset']))->assertOk()->assertDontSee('Signed contract');
    }

    public function test_documents_can_be_attached_to_every_kind_of_thing_the_spec_names(): void
    {
        $this->assertSame(['asset', 'verification_record', 'reconciliation_exception', 'incident', 'problem', 'change', 'sla_review', 'contract'], array_keys(DocumentSubjects::TYPES));
        $change = $this->change();
        $doc = $this->inOrg(fn () => $this->docs()->attach($this->admin, 'change', $change, $this->pdf('chg'), 'Backout plan', 'other'));

        $this->actingAs($this->admin)->get(route('changes.show', $change))->assertOk()->assertSee('Backout plan');
        $this->assertSame($change->reference, DocumentSubjects::reference('change', $change));
        $this->assertNotNull(DocumentSubjects::lookup('change', strtolower($change->reference)));
        $this->assertNull(DocumentSubjects::lookup('change', 'CHG-999999'));
        $this->assertSame($doc->id, $this->inOrg(fn () => RegisterDocument::query()->firstOrFail()->id));
    }
}
