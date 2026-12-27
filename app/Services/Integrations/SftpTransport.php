<?php

declare(strict_types=1);

namespace App\Services\Integrations;

/**
 * The little the platform needs from an SFTP client: connect, say which host key the server showed, sign in, and copy ONE named file to a local path. Nothing lists a
 * directory, runs a command, uploads or deletes. The real client is behind this interface so that the rest can be tested without a server.
 */
interface SftpTransport
{
    public function connect(string $host, int $port): void;

    /** The server's host key as OpenSSH shows it: "SHA256:" and 43 base64 characters. */
    public function hostKeyFingerprint(): string;

    /** @param  'password'|'key'  $method */
    public function login(string $username, string $method, string $secret): bool;

    /** @throws SourceFailed when the file is missing, unreadable or larger than $maxBytes */
    public function download(string $remotePath, string $localPath, int $maxBytes): void;

    public function close(): void;
}
