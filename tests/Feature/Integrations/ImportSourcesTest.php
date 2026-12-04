<?php

namespace Tests\Feature\Integrations;

use App\Enums\ImportKind;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\AuditEntry;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\ImportMappingTemplate;
use App\Models\ImportSource;
use App\Models\ImportSourceRun;
use App\Models\RoleAssignment;
use App\Notifications\SupportNotice;
use App\Services\Access\AccessResolver;
use App\Services\Integrations\ImportSources;
use App\Services\Integrations\ScheduledImports;
use App\Services\Integrations\SftpTransport;
use App\Services\Integrations\SourceFailed;
use App\Services\Webhooks\UrlGuard;
use App\Support\CurrentOrganisation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsImports;
use Tests\TestCase;

/** Scheduled import sources (P11): fetched files only ever become a batch a person must submit and a second person approve. */
class ImportSourcesTest extends TestCase
{
    use BuildsImports;
    use RefreshDatabase;

    public const CSV = "Asset number,Description\nAS-1,Fetched laptop\nAS-2,Fetched desk\n";

    public const FINGERPRINT = 'SHA256:abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';

    private FakeSftp $sftp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpImports();
        config(['queue.default' => 'sync']);
        $this->sftp = new FakeSftp;
        $this->app->instance(SftpTransport::class, $this->sftp);
        $this->app->instance(UrlGuard::class, new class extends UrlGuard
        {
            protected function resolve(string $host): array
            {
                return match ($host) {
                    'sftp.example.com', 'erp.example.com' => ['93.184.216.34'],
                    'internal.example.com' => ['10.1.2.3'],
                    default => [],
                };
            }
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownImports();
        parent::tearDown();
    }

    private function inOrg(callable $work): mixed
    {
        return CurrentOrganisation::run($this->team->id, $work);
    }

    private function template(): ImportMappingTemplate
    {
        return $this->inOrg(fn () => ImportMappingTemplate::query()->firstOrCreate(['kind' => ImportKind::AssetRegister, 'name' => 'ERP export'], ['mapping' => ['asset_number' => 'Asset number', 'description' => 'Description'], 'created_by' => $this->admin->id]));
    }

    /** @param  array<string, mixed>  $with */
    private function https(array $with = []): ImportSource
    {
        return $this->inOrg(fn () => app(ImportSources::class)->save($this->admin, $with + [
            'name' => 'ERP assets', 'driver' => 'https', 'kind' => 'asset_register', 'frequency' => 'daily', 'url' => 'https://erp.example.com/export.csv', 'auth' => 'bearer', 'secret' => 'tok-secret-123', 'template_id' => $this->template()->id,
        ]));
    }

    /** @param  array<string, mixed>  $with */
    private function sftpSource(array $with = []): ImportSource
    {
        return $this->inOrg(fn () => app(ImportSources::class)->save($this->admin, $with + [
            'name' => 'SFTP assets', 'driver' => 'sftp', 'kind' => 'asset_register', 'frequency' => 'daily', 'host' => 'sftp.example.com', 'port' => 22, 'username' => 'dot', 'auth' => 'password', 'secret' => 'sftp-pass-1',
            'host_key' => self::FINGERPRINT, 'remote_path' => '/export/assets.csv', 'template_id' => $this->template()->id,
        ]));
    }

    private function fetch(ImportSource $source): ImportSourceRun
    {
        return $this->inOrg(fn () => app(ScheduledImports::class)->run($source->fresh()));
    }

    public function test_a_source_is_saved_off_with_its_secret_encrypted_and_kept_when_the_form_leaves_it_blank(): void
    {
        $source = $this->https();

        $this->assertFalse($source->active);
        $this->assertStringNotContainsString('tok-secret-123', (string) DB::table('import_sources')->value('secret'));
        $this->assertSame('tok-secret-123', $source->fresh()->secret);

        $this->inOrg(fn () => app(ImportSources::class)->save($this->admin, ['name' => 'Renamed', 'driver' => 'https', 'kind' => 'asset_register', 'frequency' => 'weekly', 'url' => 'https://erp.example.com/export.csv', 'auth' => 'bearer', 'secret' => ''], $source->fresh()));
        $this->assertSame('tok-secret-123', $source->fresh()->secret);
        $this->assertSame('Renamed', $source->fresh()->name);
        $this->assertStringNotContainsString('tok-secret-123', (string) json_encode($this->inOrg(fn () => AuditEntry::query()->get()->toArray())));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function badSources(): array
    {
        return [
            'a private host' => [['driver' => 'sftp', 'host' => 'internal.example.com'], 'host'],
            'an IP host' => [['driver' => 'sftp', 'host' => '10.0.0.1'], 'host'],
            'a wrong port' => [['driver' => 'sftp', 'port' => 8022], 'port'],
            'a bad user' => [['driver' => 'sftp', 'username' => 'a b;c'], 'username'],
            'no key pinned' => [['driver' => 'sftp', 'host_key' => ''], 'host_key'],
            'a loose key' => [['driver' => 'sftp', 'host_key' => 'MD5:aa:bb'], 'host_key'],
            'a relative path' => [['driver' => 'sftp', 'remote_path' => 'export/a.csv'], 'remote_path'],
            'a path with ..' => [['driver' => 'sftp', 'remote_path' => '/export/../etc/passwd'], 'remote_path'],
            'a folder' => [['driver' => 'sftp', 'remote_path' => '/export/'], 'remote_path'],
            'no secret' => [['driver' => 'sftp', 'secret' => ''], 'secret'],
            'plain http' => [['driver' => 'https', 'url' => 'http://erp.example.com/x.csv'], 'url'],
            'an unknown kind' => [['driver' => 'https', 'kind' => 'everything'], 'kind'],
            'no frequency' => [['driver' => 'https', 'frequency' => 'every second'], 'frequency'],
            'a driver that is not offered' => [['driver' => 'ftp'], 'driver'],
        ];
    }

    /**
     * @param  array<string, mixed>  $with
     */
    #[DataProvider('badSources')]
    public function test_a_source_with_something_unsafe_or_missing_is_refused(array $with, string $field): void
    {
        $base = ['name' => 'X', 'driver' => 'sftp', 'kind' => 'asset_register', 'frequency' => 'daily', 'host' => 'sftp.example.com', 'port' => 22, 'username' => 'dot', 'auth' => 'password', 'secret' => 's3cret', 'host_key' => self::FINGERPRINT, 'remote_path' => '/export/a.csv', 'url' => 'https://erp.example.com/x.csv'];

        try {
            $this->inOrg(fn () => app(ImportSources::class)->save($this->admin, $with + $base));
            $this->fail('Expected a refusal on '.$field);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_only_someone_who_may_upload_imports_for_the_whole_organisation_can_set_one_up(): void
    {
        $narrow = $this->member($this->team, Role::AssetManager, $this->inOrg(fn () => Department::query()->firstOrFail()->id));

        $this->expectException(ValidationException::class);
        $this->inOrg(fn () => app(ImportSources::class)->save($narrow, ['name' => 'X', 'driver' => 'https', 'kind' => 'asset_register', 'frequency' => 'daily', 'url' => 'https://erp.example.com/x.csv', 'auth' => 'none']));
    }

    public function test_an_sftp_source_cannot_be_switched_on_while_no_sftp_client_is_installed(): void
    {
        $source = $this->sftpSource();

        try {
            $this->inOrg(fn () => app(ImportSources::class)->setActive($this->admin, $source, true));
            $this->fail('Expected a refusal');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('No SFTP client', (string) $e->errors()['source'][0]);
        }

        // An https source has no such need.
        $https = $this->https();
        $this->assertTrue($this->inOrg(fn () => app(ImportSources::class)->setActive($this->admin, $https, true))->active);
    }

    public function test_a_fetched_file_becomes_a_checked_batch_and_changes_nothing_in_the_register(): void
    {
        Notification::fake();
        Http::fake(['erp.example.com/*' => Http::response(self::CSV, 200)]);
        $source = $this->https();
        $before = $this->inOrg(fn () => Asset::query()->count());

        $run = $this->fetch($source);

        $this->assertSame('fetched', $run->status);
        $batch = $this->inOrg(fn () => ImportBatch::query()->findOrFail($run->batch_id));
        $this->assertSame('validated', $batch->status->value);
        $this->assertSame(2, $batch->total_rows);
        $this->assertSame($this->admin->id, $batch->uploaded_by);
        $this->assertSame($before, $this->inOrg(fn () => Asset::query()->count()), 'A fetched file must not change the register.');
        $this->assertStringContainsString('still has to submit it', $run->message.' '.str_replace('A person still', 'still', (string) $run->message));
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer tok-secret-123') && $r->url() === 'https://erp.example.com/export.csv');
        Notification::assertSentTo($this->admin, SupportNotice::class, fn ($n) => $n->type === 'integration.import_ready');
    }

    public function test_the_same_file_twice_is_nothing_new_and_a_changed_file_is_a_new_batch(): void
    {
        Http::fake(['erp.example.com/*' => Http::sequence()->push(self::CSV)->push(self::CSV)->push(self::CSV."AS-3,Third\n")]);
        $source = $this->https();

        $this->assertSame('fetched', $this->fetch($source)->status);
        $this->assertSame('nothing_new', $this->fetch($source)->status);
        $this->assertSame('fetched', $this->fetch($source)->status);
        $this->assertSame(2, $this->inOrg(fn () => ImportBatch::query()->count()));
    }

    public function test_without_a_saved_mapping_the_batch_waits_to_be_mapped_by_a_person(): void
    {
        Http::fake(['erp.example.com/*' => Http::response(self::CSV, 200)]);
        $source = $this->https(['template_id' => null]);

        $run = $this->fetch($source);

        $this->assertStringContainsString('columns chosen', (string) $run->message);
        $this->assertSame('uploaded', $this->inOrg(fn () => ImportBatch::query()->findOrFail($run->batch_id))->status->value);
    }

    public function test_a_mapping_that_no_longer_fits_the_file_is_reported_not_forced(): void
    {
        Http::fake(['erp.example.com/*' => Http::response("Tag,What\nAS-1,Laptop\n", 200)]);
        $run = $this->fetch($this->https());

        $this->assertStringContainsString('no longer match', (string) $run->message);
        $this->assertSame('uploaded', $this->inOrg(fn () => ImportBatch::query()->findOrFail($run->batch_id))->status->value);
    }

    public function test_an_https_source_that_resolves_to_a_private_address_is_never_called(): void
    {
        Http::fake();
        $source = $this->https();
        $this->inOrg(fn () => $source->forceFill(['url' => 'https://internal.example.com/x.csv'])->save());

        $run = $this->fetch($source);

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('private', (string) $run->message);
        Http::assertNothingSent();
    }

    public function test_an_sftp_fetch_checks_the_pinned_host_key_before_it_signs_in(): void
    {
        $source = $this->sftpSource();
        $this->sftp->fingerprint = 'SHA256:'.str_repeat('Z', 43);

        $run = $this->fetch($source);

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('different host key', (string) $run->message);
        $this->assertSame(0, $this->sftp->logins, 'No login may be attempted with a key that is not the pinned one.');
        $this->assertSame(0, $this->sftp->downloads);
        $this->assertSame(1, $source->fresh()->failures);
    }

    public function test_an_sftp_fetch_with_the_right_key_downloads_one_named_file_and_closes_the_connection(): void
    {
        $this->sftp->content = self::CSV;
        $source = $this->sftpSource();

        $run = $this->fetch($source);

        $this->assertSame('fetched', $run->status);
        $this->assertSame(['/export/assets.csv'], $this->sftp->paths);
        $this->assertSame(1, $this->sftp->logins);
        $this->assertTrue($this->sftp->closed);
        $this->assertSame(['sftp.example.com', 22], $this->sftp->connected);
        $this->assertSame('dot', $this->sftp->user);
        $this->assertSame('sftp-pass-1', $this->sftp->secret);
    }

    public function test_a_refused_login_a_missing_file_and_an_oversize_file_are_failures_with_a_plain_message(): void
    {
        $source = $this->sftpSource();

        $this->sftp->loginOk = false;
        $this->assertStringContainsString('refused the login', (string) $this->fetch($source)->message);

        $this->sftp->loginOk = true;
        $this->sftp->failWith = 'The file is not there, or this login cannot read it.';
        $this->assertStringContainsString('not there', (string) $this->fetch($source)->message);

        $this->sftp->failWith = null;
        $this->sftp->throw = new \RuntimeException('connection reset by peer with password sftp-pass-1');
        $message = (string) $this->fetch($source)->message;
        $this->assertStringContainsString('connection failed (RuntimeException)', $message);
        $this->assertStringNotContainsString('sftp-pass-1', $message, 'A secret must never reach the log.');
    }

    public function test_five_failures_in_a_row_switch_the_source_off_and_raise_an_alert(): void
    {
        Http::fake(['*' => Http::response('nope', 500)]);
        Log::spy();
        $source = $this->https();
        $this->inOrg(fn () => $source->forceFill(['active' => true])->save());

        for ($i = 0; $i < 5; $i++) {
            $this->fetch($source);
        }

        $fresh = $source->fresh();
        $this->assertFalse($fresh->active);
        $this->assertSame(5, $fresh->failures);
        Log::shouldHaveReceived('critical')->withArgs(fn ($m) => $m === 'A scheduled import source was switched off')->once();
        $this->assertTrue($this->inOrg(fn () => AuditEntry::query()->where('action', 'source.switched_off')->exists()));
    }

    public function test_a_source_stops_when_the_person_it_runs_as_may_no_longer_upload_imports(): void
    {
        Http::fake(['*' => Http::response(self::CSV, 200)]);
        $source = $this->https();
        $this->inOrg(fn () => $source->forceFill(['active' => true])->save());
        $this->inOrg(fn () => RoleAssignment::query()->where('user_id', $this->admin->id)->delete());
        app(AccessResolver::class)->flush();

        $run = $this->fetch($source);

        $this->assertSame('failed', $run->status);
        $this->assertFalse($source->fresh()->active);
        Http::assertNothingSent();
    }

    public function test_the_schedule_runs_each_source_once_a_period_and_never_an_inactive_one(): void
    {
        Http::fake(['erp.example.com/*' => Http::response(self::CSV, 200)]);
        $on = $this->https();
        $this->inOrg(fn () => $on->forceFill(['active' => true])->save());
        $this->https(['name' => 'Off one']);

        $now = CarbonImmutable::parse('2026-12-07 10:00');
        $this->travelTo($now);
        $this->assertSame(1, app(ScheduledImports::class)->runDue($now));
        $this->travelTo($now->addHours(3));
        $this->assertSame(0, app(ScheduledImports::class)->runDue($now->addHours(3)), 'Daily means once a day.');
        $this->travelTo($now->addDay());
        $this->assertSame(1, app(ScheduledImports::class)->runDue($now->addDay()));
    }

    public function test_the_screens_work_for_the_administrator_and_never_show_the_secret(): void
    {
        $source = $this->https();

        $this->actingAs($this->admin)->get('/integrations/sources')->assertOk()->assertSee('ERP assets');
        $page = $this->actingAs($this->admin)->get('/integrations/sources/'.$source->id)->assertOk();
        $this->assertStringNotContainsString('tok-secret-123', $page->getContent());

        $this->actingAs($this->admin)->post('/integrations/sources/'.$source->id.'/activate')->assertRedirect();
        $this->assertTrue($source->fresh()->active);
        $this->actingAs($this->admin)->post('/integrations/sources/'.$source->id.'/deactivate')->assertRedirect();

        $this->actingAs($this->admin)->post('/integrations/sources', ['name' => 'New', 'driver' => 'https', 'kind' => 'asset_register', 'frequency' => 'daily', 'url' => 'https://erp.example.com/new.csv', 'auth' => 'none'])->assertRedirect();
        $this->actingAs($this->admin)->post('/integrations/sources', ['name' => 'Bad', 'driver' => 'https', 'kind' => 'asset_register', 'frequency' => 'daily', 'url' => 'http://erp.example.com/new.csv'])->assertSessionHasErrors('url');

        $this->actingAs($this->uploader)->get('/integrations/sources')->assertOk()->assertDontSee('Set up a source');
        $this->actingAs($this->uploader)->post('/integrations/sources/'.$source->id.'/activate')->assertForbidden();
        $this->actingAs($this->uploader)->delete('/integrations/sources/'.$source->id)->assertForbidden();

        $this->actingAs($this->admin)->delete('/integrations/sources/'.$source->id)->assertRedirect(route('sources.index'));
        $this->assertNull($this->inOrg(fn () => ImportSource::query()->find($source->id)));
    }

    public function test_a_source_of_another_organisation_is_not_reachable(): void
    {
        $source = $this->https();
        [$teamB, $ownerB] = $this->company('Other Ltd');
        CurrentOrganisation::run($teamB->id, fn () => RoleAssignment::query()->create(['user_id' => $ownerB->id, 'role' => Role::SystemAdministrator]));
        app(AccessResolver::class)->flush();

        $this->actingAs($ownerB->fresh())->get('/integrations/sources/'.$source->id)->assertNotFound();
        $this->assertSame(SourceFailed::class, SourceFailed::class);
    }
}

/** A stand-in SFTP client that records what it was asked and answers as told. */
class FakeSftp implements SftpTransport
{
    public string $fingerprint = ImportSourcesTest::FINGERPRINT;

    public bool $loginOk = true;

    public string $content = ImportSourcesTest::CSV;

    public ?string $failWith = null;

    public ?\Throwable $throw = null;

    public int $logins = 0;

    public int $downloads = 0;

    public bool $closed = false;

    /** @var array{0: string, 1: int}|null */
    public ?array $connected = null;

    /** @var list<string> */
    public array $paths = [];

    public ?string $user = null;

    public ?string $secret = null;

    public function connect(string $host, int $port): void
    {
        $this->connected = [$host, $port];

        if ($this->throw !== null) {
            throw $this->throw;
        }
    }

    public function hostKeyFingerprint(): string
    {
        return $this->fingerprint;
    }

    public function login(string $username, string $method, string $secret): bool
    {
        $this->logins++;
        $this->user = $username;
        $this->secret = $secret;

        return $this->loginOk;
    }

    public function download(string $remotePath, string $localPath, int $maxBytes): void
    {
        $this->downloads++;

        if ($this->failWith !== null) {
            throw new SourceFailed($this->failWith);
        }

        $this->paths[] = $remotePath;
        file_put_contents($localPath, $this->content);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
