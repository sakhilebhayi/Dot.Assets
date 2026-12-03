<?php

namespace Tests\Feature\Verification;

use App\Enums\Role;
use App\Models\User;
use App\Models\VerificationPhoto;
use App\Models\VerificationRecord;
use App\Support\CurrentOrganisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsVerification;
use Tests\TestCase;

/** Photographs taken during a scan: identified by content, stripped of metadata, kept private, reached only through a signed address. */
class PhotosTest extends TestCase
{
    use BuildsVerification;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpVerification();
    }

    protected function tearDown(): void
    {
        $this->tearDownVerification();
        parent::tearDown();
    }

    /** A real JPEG with an Exif block (a position and a device name) spliced in after the start-of-image marker. */
    private function jpegWithExif(int $width = 40, int $height = 30, int $variant = 0): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 20 + $variant, 120, 200));
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();

        $payload = "Exif\0\0LEAKED-GPS-51.5N-0.12W-PHONE-MODEL-X";
        $segment = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return substr($jpeg, 0, 2).$segment.substr($jpeg, 2);
    }

    private function record(): VerificationRecord
    {
        $project = $this->project();
        $r = $this->send($this->verifier, [$this->scan($project, $this->assets[0]->barcode)]);

        return CurrentOrganisation::run($this->team->id, fn () => VerificationRecord::query()->findOrFail($r[0]['record_id']));
    }

    private function upload(User $who, VerificationRecord $record, string $bytes, string $name = 'p.jpg'): TestResponse
    {
        return $this->actingAs($who)->postJson('/verification/records/'.$record->id.'/photos', ['photo' => UploadedFile::fake()->createWithContent($name, $bytes)]);
    }

    public function test_a_photograph_is_re_encoded_without_its_metadata_and_kept_on_the_private_disk(): void
    {
        $record = $this->record();
        $original = $this->jpegWithExif();
        $this->assertStringContainsString('LEAKED-GPS', $original);

        $res = $this->upload($this->verifier, $record, $original)->assertCreated();

        $photo = CurrentOrganisation::run($this->team->id, fn () => VerificationPhoto::query()->findOrFail($res->json('id')));
        $stored = Storage::disk('local')->get($photo->path);

        $this->assertStringNotContainsString('LEAKED-GPS', $stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertSame(IMAGETYPE_JPEG, getimagesizefromstring($stored)[2]);
        $this->assertStringStartsWith("verification/{$this->team->id}/", $photo->path);
        $this->assertStringNotContainsString('public', $photo->path);
        $this->assertSame(hash('sha256', $stored), $photo->sha256);
    }

    public function test_a_large_picture_is_scaled_down(): void
    {
        $record = $this->record();
        $res = $this->upload($this->verifier, $record, $this->jpegWithExif(3200, 1000))->assertCreated();

        $photo = CurrentOrganisation::run($this->team->id, fn () => VerificationPhoto::query()->findOrFail($res->json('id')));
        [$w, $h] = getimagesizefromstring((string) Storage::disk('local')->get($photo->path));

        $this->assertSame(2000, $w);
        $this->assertLessThanOrEqual(2000, $h);
    }

    public function test_something_that_is_not_a_picture_is_refused_whatever_it_is_called(): void
    {
        $record = $this->record();

        $this->upload($this->verifier, $record, '<?php echo "hi"; ?>', 'shell.jpg')->assertStatus(422)->assertJsonPath('error', 'Only JPEG, PNG or WebP photographs are accepted.');
        $this->upload($this->verifier, $record, "GIF89a\x01\x00\x01\x00\x00\x00\x00;", 'cat.jpg')->assertStatus(422);
        $this->actingAs($this->verifier)->postJson('/verification/records/'.$record->id.'/photos', ['photo' => UploadedFile::fake()->create('big.jpg', 9000)])->assertStatus(422);
        $this->actingAs($this->verifier)->postJson('/verification/records/'.$record->id.'/photos', [])->assertStatus(422);
        $this->assertSame(0, CurrentOrganisation::run($this->team->id, fn () => VerificationPhoto::query()->count()));
    }

    public function test_the_same_picture_twice_is_kept_once_and_a_scan_holds_at_most_four(): void
    {
        $record = $this->record();

        $a = $this->upload($this->verifier, $record, $this->jpegWithExif(40, 30, 0))->assertCreated();
        $b = $this->upload($this->verifier, $record, $this->jpegWithExif(40, 30, 0))->assertCreated();
        $this->assertSame($a->json('id'), $b->json('id'));

        foreach ([1, 2, 3] as $n) {
            $this->upload($this->verifier, $record, $this->jpegWithExif(40, 30, $n * 30))->assertCreated();
        }

        $this->upload($this->verifier, $record, $this->jpegWithExif(40, 30, 200))->assertStatus(422)->assertJsonPath('error', 'A scan can hold at most 4 photographs.');
        $this->assertSame(4, CurrentOrganisation::run($this->team->id, fn () => VerificationPhoto::query()->count()));
    }

    public function test_only_the_verifier_who_made_the_scan_may_add_photographs(): void
    {
        $record = $this->record();

        $this->upload($this->otherVerifier, $record, $this->jpegWithExif())->assertNotFound();
        $this->upload($this->manager, $record, $this->jpegWithExif())->assertForbidden();
    }

    public function test_a_photograph_is_read_only_through_a_signed_address_by_someone_who_may_see_the_project(): void
    {
        // The rival company's manager is made first: switching people between requests inside one test can leave the previous person's company on the guard.
        [$rival] = $this->company('Rival Ltd');
        $rivalManager = $this->member($rival, Role::AssetManager);
        $record = $this->record();
        $url = $this->upload($this->verifier, $record, $this->jpegWithExif())->assertCreated()->json('url');

        $this->actingAs($this->verifier)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->manager)->get($url)->assertOk();
        $this->actingAs($this->verifier)->get(strtok($url, '?'))->assertForbidden();
        $this->actingAs($this->verifier)->get($url.'x')->assertForbidden();
        $this->actingAs($this->member($this->team, Role::VerificationOfficer))->get($url)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($rivalManager)->get($url)->assertNotFound();
    }

    public function test_once_the_results_are_approved_nothing_can_be_added(): void
    {
        $record = $this->record();
        CurrentOrganisation::run($this->team->id, fn () => $record->project->forceFill(['reviewed_at' => now(), 'reviewed_by' => $this->supervisor->id, 'status' => 'closed'])->save());

        $this->upload($this->verifier, $record, $this->jpegWithExif())->assertStatus(422);
    }
}
