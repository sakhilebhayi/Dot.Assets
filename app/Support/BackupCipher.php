<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Optional encryption of a backup file at rest (EA round 2). Streamed in one-megabyte chunks with libsodium's secretstream, so a database of any size is
 * never held in memory, and a changed, cut or reordered file fails to decrypt. The key is derived from APP_KEY, so the same key that opens the application
 * opens the backup: lose APP_KEY and an encrypted backup is unreadable (docs/ops/backup-restore.md says so).
 */
final class BackupCipher
{
    private const CHUNK = 1048576;

    private const MAGIC = 'DABK1';

    public static function enabled(): bool
    {
        return (bool) config('assets.operations.backup_encrypt', false);
    }

    private static function key(): string
    {
        $raw = (string) config('app.key');
        $raw = str_starts_with($raw, 'base64:') ? (string) base64_decode(substr($raw, 7), true) : $raw;

        if ($raw === '') {
            throw new RuntimeException('There is no APP_KEY to derive the backup key from.');
        }

        return hash_hkdf('sha256', $raw, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, 'dot-assets-backup');
    }

    /**
     * A signature over a backup's manifest, made with a key derived from APP_KEY (a different derivation from the encryption key). The manifest holds the file's hash, so
     * without a signature anybody who can write to the backups folder could swap the database copy and the manifest together; with it, only the application's own key can.
     */
    public static function sign(string $data): string
    {
        $raw = (string) config('app.key');
        $raw = str_starts_with($raw, 'base64:') ? (string) base64_decode(substr($raw, 7), true) : $raw;

        if ($raw === '') {
            throw new RuntimeException('There is no APP_KEY to sign the backup with.');
        }

        return hash_hmac('sha256', $data, hash_hkdf('sha256', $raw, 32, 'dot-assets-backup-manifest'));
    }

    public static function encryptFile(string $plain, string $target): void
    {
        $in = fopen($plain, 'rb');
        $out = fopen($target, 'wb');

        if ($in === false || $out === false) {
            throw new RuntimeException('The backup could not be encrypted: a file could not be opened.');
        }

        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push(self::key());
        fwrite($out, self::MAGIC.$header);

        while (! feof($in)) {
            $chunk = (string) fread($in, self::CHUNK);
            $last = feof($in);
            fwrite($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
        }

        fclose($in);
        fclose($out);
        @chmod($target, 0600);
    }

    public static function decryptFile(string $encrypted, string $target): void
    {
        $in = fopen($encrypted, 'rb');
        $out = fopen($target, 'wb');

        if ($in === false || $out === false) {
            throw new RuntimeException('The backup could not be decrypted: a file could not be opened.');
        }

        $magic = (string) fread($in, strlen(self::MAGIC));
        $header = (string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);

        if ($magic !== self::MAGIC || strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new RuntimeException('This is not an encrypted Dot.Assets backup.');
        }

        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, self::key());
        $final = false;

        while (! feof($in)) {
            $chunk = (string) fread($in, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);

            if ($chunk === '') {
                break;
            }

            $plain = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);

            if ($plain === false) {
                throw new RuntimeException('The backup is damaged or was encrypted with a different key.');
            }

            fwrite($out, $plain[0]);
            $final = $plain[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
        }

        fclose($in);
        fclose($out);

        if (! $final) {
            throw new RuntimeException('The backup was cut short.');
        }
    }
}
