<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use Throwable;

/**
 * The real SFTP client, on phpseclib 3 when it is installed (`composer require phpseclib/phpseclib`, an owner decision: nothing here adds a dependency). The class
 * names are strings so that the platform loads and its tests run without the library. Not exercised against a live server in the build; see docs/programme/P11_REPORT.md.
 */
class PhpseclibSftp implements SftpTransport
{
    private const SFTP = 'phpseclib3\\Net\\SFTP';

    private const LOADER = 'phpseclib3\\Crypt\\PublicKeyLoader';

    private ?object $client = null;

    public static function installed(): bool
    {
        return class_exists(self::SFTP) && class_exists(self::LOADER);
    }

    public function connect(string $host, int $port): void
    {
        $class = self::SFTP;
        // The library is optional (an owner decision), so the class is named by a string and PHPStan cannot see it.
        $this->client = new $class($host, $port, 15); // @phpstan-ignore class.notFound
    }

    public function hostKeyFingerprint(): string
    {
        $key = (string) $this->client()->getServerPublicHostKey();
        $blob = base64_decode((string) (explode(' ', trim($key))[1] ?? ''), true);

        if ($blob === false || $blob === '') {
            throw new SourceFailed('The server did not show a host key.');
        }

        return 'SHA256:'.rtrim(base64_encode(hash('sha256', $blob, true)), '=');
    }

    public function login(string $username, string $method, string $secret): bool
    {
        try {
            $loader = self::LOADER;
            $credential = $method === 'key' ? $loader::load($secret) : $secret;

            return (bool) $this->client()->login($username, $credential);
        } catch (Throwable) {
            return false;
        }
    }

    public function download(string $remotePath, string $localPath, int $maxBytes): void
    {
        $size = $this->client()->filesize($remotePath);

        if ($size === false) {
            throw new SourceFailed('The file is not there, or this login cannot read it.');
        }

        if ((int) $size > $maxBytes) {
            throw new SourceFailed('The file is larger than '.round($maxBytes / 1048576).' MB.');
        }

        if ($this->client()->get($remotePath, $localPath) !== true) {
            throw new SourceFailed('The file could not be copied.');
        }
    }

    public function close(): void
    {
        try {
            $this->client?->disconnect();
        } catch (Throwable) {
            // Closing a connection that is already gone is not a failure.
        }

        $this->client = null;
    }

    private function client(): object
    {
        return $this->client ?? throw new SourceFailed('Not connected.');
    }
}
