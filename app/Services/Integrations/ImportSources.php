<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Enums\ImportKind;
use App\Enums\Permission;
use App\Models\ImportMappingTemplate;
use App\Models\ImportSource;
use App\Models\User;
use App\Services\Access\AccessResolver;
use App\Services\Audit\AuditLog;
use App\Services\Webhooks\UrlGuard;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Setting up scheduled import sources (spec sections 30 and 12): an SFTP server or an https export that is fetched on a schedule and handed to the same import
 * pipeline as an upload. A source is OFF when made. Its password, key or token is stored encrypted, shown to nobody afterwards and kept when the form is saved with it
 * left blank. The person who sets it up is the person the imports run as, so it only works while they may upload imports for the whole organisation.
 */
class ImportSources
{
    public const FREQUENCIES = ['daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month'];

    public function __construct(private readonly AccessResolver $access, private readonly AuditLog $audit, private readonly UrlGuard $guard) {}

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function save(User $actor, array $input, ?ImportSource $source = null): ImportSource
    {
        if (! $this->access->canAcrossOrganisation($actor, Permission::ImportsUpload)) {
            throw ValidationException::withMessages(['name' => 'Scheduled imports run as you, so you need the right to upload imports for the whole organisation.']);
        }

        if ($source === null && ImportSource::query()->count() >= (int) config('assets.sources.max_sources')) {
            throw ValidationException::withMessages(['name' => 'An organisation can have '.config('assets.sources.max_sources').' import sources.']);
        }

        $driver = (string) ($input['driver'] ?? $source?->driver);
        $kind = ImportKind::tryFrom((string) ($input['kind'] ?? '')) ?? throw ValidationException::withMessages(['kind' => 'Choose what the file contains.']);
        $name = trim((string) ($input['name'] ?? ''));

        if ($name === '' || mb_strlen($name) > 120) {
            throw ValidationException::withMessages(['name' => 'Give the source a name of up to 120 characters.']);
        }

        if (! isset(self::FREQUENCIES[(string) ($input['frequency'] ?? '')])) {
            throw ValidationException::withMessages(['frequency' => 'Choose how often to fetch.']);
        }

        $template = null;

        if (filled($input['template_id'] ?? null)) {
            $template = ImportMappingTemplate::query()->where('kind', $kind->value)->find((int) $input['template_id']) ?? throw ValidationException::withMessages(['template_id' => 'Choose one of the saved mappings for this kind of file, or none.']);
        }

        $values = ['name' => $name, 'driver' => $driver, 'kind' => $kind->value, 'template_id' => $template?->getKey(), 'frequency' => (string) $input['frequency']];
        $secret = trim((string) ($input['secret'] ?? ''));

        if ($driver === 'sftp') {
            $values += $this->sftp($input, $secret, $source);
        } elseif ($driver === 'https') {
            $values += $this->https($input, $secret, $source);
        } else {
            throw ValidationException::withMessages(['driver' => 'Choose SFTP or an https export.']);
        }

        if ($secret !== '') {
            $values['secret'] = $secret;
        }

        $creating = $source === null;
        $source ??= new ImportSource(['created_by' => $actor->getKey(), 'active' => false]);
        $source->forceFill($values);

        // The person it runs as is whoever last saved it with a new secret or address; simplest and safest is whoever saves it.
        $source->created_by = $actor->getKey();
        $source->save();

        $this->audit->record($creating ? 'source.created' : 'source.updated', ['subject_type' => 'import_source', 'subject_id' => (int) $source->getKey(), 'actor' => $actor, 'after' => ['name' => $name, 'driver' => $driver, 'kind' => $kind->value, 'frequency' => $values['frequency'], 'secret_changed' => $secret !== '']]);

        return $source;
    }

    public function setActive(User $actor, ImportSource $source, bool $active): ImportSource
    {
        if ($active) {
            if (! $this->access->canAcrossOrganisation($actor, Permission::ImportsUpload)) {
                throw ValidationException::withMessages(['source' => 'Scheduled imports run as you, so you need the right to upload imports for the whole organisation.']);
            }

            if ($source->driver === 'sftp' && ! PhpseclibSftp::installed()) {
                throw ValidationException::withMessages(['source' => 'No SFTP client is installed on this host, so an SFTP source cannot be switched on.']);
            }

            $source->created_by = $actor->getKey();
        }

        $source->forceFill(['active' => $active, 'failures' => $active ? 0 : $source->failures])->save();
        $this->audit->record($active ? 'source.switched_on' : 'source.switched_off', ['subject_type' => 'import_source', 'subject_id' => (int) $source->getKey(), 'actor' => $actor]);

        return $source;
    }

    public function delete(User $actor, ImportSource $source): void
    {
        $id = (int) $source->getKey();
        $name = $source->name;
        $source->delete();
        $this->audit->record('source.deleted', ['subject_type' => 'import_source', 'subject_id' => $id, 'actor' => $actor, 'after' => ['name' => $name]]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function sftp(array $input, string $secret, ?ImportSource $source): array
    {
        $host = strtolower(trim((string) ($input['host'] ?? '')));

        try {
            $this->guard->publicAddresses($host);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['host' => $e->getMessage()]);
        }

        $port = (int) ($input['port'] ?? 22);

        if (! in_array($port, [22, 2222], true)) {
            throw ValidationException::withMessages(['port' => 'Only port 22 or 2222 is allowed.']);
        }

        $username = trim((string) ($input['username'] ?? ''));

        if (preg_match('/^[A-Za-z0-9._@-]{1,80}$/', $username) !== 1) {
            throw ValidationException::withMessages(['username' => 'Enter the user name the server gave you (letters, digits and . _ @ - only).']);
        }

        $auth = (string) ($input['auth'] ?? '');

        if (! in_array($auth, ['password', 'key'], true)) {
            throw ValidationException::withMessages(['auth' => 'Choose a password or a private key.']);
        }

        if ($secret === '' && ($source === null || $source->auth !== $auth)) {
            throw ValidationException::withMessages(['secret' => 'Enter the '.($auth === 'key' ? 'private key' : 'password').'.']);
        }

        $fingerprint = trim((string) ($input['host_key'] ?? ''));

        if (preg_match('/^SHA256:[A-Za-z0-9+\/]{43}$/', $fingerprint) !== 1) {
            throw ValidationException::withMessages(['host_key' => 'Pin the server\'s host key: its SHA256 fingerprint as ssh-keygen -lf shows it (SHA256: and 43 characters). Ask whoever runs the server.']);
        }

        $path = trim((string) ($input['remote_path'] ?? ''));

        if (preg_match('#^/[A-Za-z0-9._ /-]{1,280}$#', $path) !== 1 || str_contains($path, '..') || str_ends_with($path, '/')) {
            throw ValidationException::withMessages(['remote_path' => 'Enter the full path of one file, such as /export/assets.csv.']);
        }

        return ['host' => $host, 'port' => $port, 'username' => $username, 'auth' => $auth, 'host_key' => $fingerprint, 'remote_path' => $path, 'url' => null];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function https(array $input, string $secret, ?ImportSource $source): array
    {
        $url = trim((string) ($input['url'] ?? ''));

        try {
            $this->guard->validateShape($url);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }

        $auth = ($input['auth'] ?? '') === 'bearer' ? 'bearer' : 'none';

        if ($auth === 'bearer' && $secret === '' && $source?->auth !== 'bearer') {
            throw ValidationException::withMessages(['secret' => 'Enter the token the export needs.']);
        }

        return ['url' => $url, 'auth' => $auth, 'host' => null, 'port' => null, 'username' => null, 'host_key' => null, 'remote_path' => null];
    }
}
