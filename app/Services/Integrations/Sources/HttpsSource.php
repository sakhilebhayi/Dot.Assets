<?php

declare(strict_types=1);

namespace App\Services\Integrations\Sources;

use App\Models\ImportSource;
use App\Services\Integrations\FetchedFile;
use App\Services\Integrations\SourceFailed;
use App\Services\Webhooks\UrlGuard;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Fetches a CSV or Excel export from an https address (an ERP's export link). Same guard as webhooks: https, a public name, the connection pinned to the address
 * that was checked, no redirects, the size capped. An optional bearer token is sent, stored encrypted.
 */
class HttpsSource
{
    public function __construct(private readonly UrlGuard $guard) {}

    /**
     * curl options that stop a download as soon as it passes the cap (EA review F6): a declared size over it is refused up front, and a transfer that grows past it
     * (no or a wrong length) is cut off while streaming, so a huge file is never written to disk in full before being measured.
     *
     * @return array<int, mixed>
     */
    public static function capOptions(int $max): array
    {
        return [CURLOPT_MAXFILESIZE => $max, CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => self::overCap($max)];
    }

    /** @return \Closure(mixed, int, int, int, int): int */
    public static function overCap(int $max): \Closure
    {
        return static fn ($handle, int $downloadSize, int $downloaded): int => $downloaded > $max ? 1 : 0;
    }

    public function fetch(ImportSource $source): FetchedFile
    {
        try {
            $target = $this->guard->assertSafe((string) $source->url);
        } catch (InvalidArgumentException $e) {
            throw new SourceFailed($e->getMessage());
        }

        $max = (int) config('assets.sources.max_bytes');
        $local = (string) tempnam(sys_get_temp_dir(), 'asrc');

        try {
            $request = Http::timeout(60)->connectTimeout(10)->withoutRedirecting()->withHeaders(['User-Agent' => 'Dot-Assets-Import/1'])
                ->withOptions(['curl' => [CURLOPT_RESOLVE => $target['resolve']] + self::capOptions($max), 'sink' => $local]);

            if ($source->auth === 'bearer' && filled($source->secret)) {
                $request = $request->withToken((string) $source->secret);
            }

            $response = $request->get((string) $source->url);

            if (! $response->successful()) {
                throw new SourceFailed('The server answered '.$response->status().'.');
            }

            // A real download goes straight to the file; a faked response only has a body.
            if ((int) filesize($local) === 0 && $response->body() !== '') {
                file_put_contents($local, $response->body());
            }

            if ((int) filesize($local) > $max) {
                throw new SourceFailed('The file is larger than '.round($max / 1048576).' MB.');
            }
        } catch (SourceFailed $e) {
            @unlink($local);

            throw $e;
        } catch (Throwable $e) {
            // A transfer stopped by the cap leaves a file just over it: say so, instead of a bare "failed".
            $tooBig = (int) @filesize($local) >= $max;
            @unlink($local);

            throw new SourceFailed($tooBig ? 'The file is larger than '.round($max / 1048576).' MB.' : 'The download failed ('.class_basename($e).').');
        }

        $name = basename((string) parse_url((string) $source->url, PHP_URL_PATH)) ?: 'export.csv';

        return new FetchedFile($local, $name, (int) filesize($local));
    }
}
