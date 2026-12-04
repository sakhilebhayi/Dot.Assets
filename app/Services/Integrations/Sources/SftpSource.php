<?php

declare(strict_types=1);

namespace App\Services\Integrations\Sources;

use App\Models\ImportSource;
use App\Services\Integrations\FetchedFile;
use App\Services\Integrations\SftpTransport;
use App\Services\Integrations\SourceFailed;
use App\Services\Webhooks\UrlGuard;
use InvalidArgumentException;
use Throwable;

/**
 * Copies one named file from an SFTP server. The server must be a public host name (UrlGuard), and the host key it shows must be exactly the fingerprint the owner
 * pinned when the source was set up: a different key is a refusal, never a warning, because that is what a machine in the middle looks like. The file is only
 * copied to a temporary path; nothing on the server is listed, changed or run, and nothing fetched is ever executed.
 */
class SftpSource
{
    public function __construct(private readonly SftpTransport $transport, private readonly UrlGuard $guard) {}

    public function fetch(ImportSource $source): FetchedFile
    {
        try {
            $this->guard->publicAddresses((string) $source->host);
        } catch (InvalidArgumentException $e) {
            throw new SourceFailed($e->getMessage());
        }

        $local = (string) tempnam(sys_get_temp_dir(), 'asrc');

        try {
            $this->transport->connect((string) $source->host, (int) ($source->port ?: 22));

            if (! hash_equals((string) $source->host_key, $this->transport->hostKeyFingerprint())) {
                throw new SourceFailed('The server showed a different host key from the one pinned for it. Nothing was fetched. If the server was rebuilt on purpose, pin the new fingerprint.');
            }

            if (! $this->transport->login((string) $source->username, (string) $source->auth, (string) $source->secret)) {
                throw new SourceFailed('The server refused the login.');
            }

            $this->transport->download((string) $source->remote_path, $local, (int) config('assets.sources.max_bytes'));
        } catch (SourceFailed $e) {
            @unlink($local);

            throw $e;
        } catch (Throwable $e) {
            @unlink($local);

            throw new SourceFailed('The connection failed ('.class_basename($e).').');
        } finally {
            $this->transport->close();
        }

        return new FetchedFile($local, basename((string) $source->remote_path), (int) filesize($local));
    }
}
