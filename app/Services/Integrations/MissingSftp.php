<?php

declare(strict_types=1);

namespace App\Services\Integrations;

/** Used when no SFTP client library is installed on this host: nothing can connect, and the screens say why. */
class MissingSftp implements SftpTransport
{
    public function connect(string $host, int $port): void
    {
        throw new SourceFailed('No SFTP client is installed on this host. Ask your administrator to install one (see docs/programme/P11_REPORT.md).');
    }

    public function hostKeyFingerprint(): string
    {
        throw new SourceFailed('No SFTP client is installed on this host.');
    }

    public function login(string $username, string $method, string $secret): bool
    {
        return false;
    }

    public function download(string $remotePath, string $localPath, int $maxBytes): void
    {
        throw new SourceFailed('No SFTP client is installed on this host.');
    }

    public function close(): void {}
}
