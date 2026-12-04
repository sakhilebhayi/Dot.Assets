<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Services\Media\CleanImage;
use App\Services\Media\MediaRefused;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/**
 * Decides what an uploaded file IS from its content, never from its name or the type the browser declared (spec section 42: PDF, Excel, Word, images):
 *
 *  - PDF: starts with %PDF-. Kept as sent.
 *  - Word (.docx) and Excel (.xlsx): a zip that holds the parts of such a file. A macro-enabled file, one with an embedded program, or one that unpacks to something
 *    absurd is refused. The old binary formats (.doc, .xls) are refused too, because their macros cannot be inspected: the person is told to save them as .docx or .xlsx.
 *  - Pictures: decoded and re-encoded as a plain JPEG (CleanImage), which drops the metadata.
 *
 * Whatever is stored is only ever sent back as an attachment.
 */
class DocumentFiles
{
    public const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const EXCEL = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const MAX_PARTS = 3000;

    private const MAX_UNPACKED = 200 * 1024 * 1024;

    public function __construct(private readonly CleanImage $images) {}

    /**
     * @return array{content: string, mime: string, extension: string}
     *
     * @throws DocumentRefused
     */
    public function inspect(UploadedFile $file): array
    {
        $size = $file->getSize();
        $max = (int) config('assets.documents.max_bytes', 15 * 1024 * 1024);

        if ($size === false || $size < 1 || $size > $max) {
            throw new DocumentRefused('A document must be between 1 byte and '.round($max / 1048576).' MB.');
        }

        $path = (string) $file->getRealPath();
        $bytes = (string) file_get_contents($path);

        if (str_starts_with($bytes, '%PDF-')) {
            $this->refuseActivePdf($bytes);

            return ['content' => $bytes, 'mime' => 'application/pdf', 'extension' => 'pdf'];
        }

        if (str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            throw new DocumentRefused('That is an old Word or Excel file (.doc or .xls). Open it and save it as .docx or .xlsx, then send it again.');
        }

        if (str_starts_with($bytes, "PK\x03\x04")) {
            return $this->office($path, $bytes);
        }

        try {
            return ['content' => $this->images->fromUpload($file), 'mime' => 'image/jpeg', 'extension' => 'jpg'];
        } catch (MediaRefused) {
            throw new DocumentRefused('Only PDF, Word (.docx), Excel (.xlsx) and picture files can be attached.');
        }
    }

    /**
     * A PDF that can run something when it is opened (a script, a launch action, a file hidden inside) is refused. Names in a PDF may be written with `#xx`
     * escapes (`/Java#53cript`), so they are decoded before they are looked for. Content packed inside compressed object streams cannot be seen here; the
     * file is still only ever served as an attachment under a sandboxing policy.
     *
     * @throws DocumentRefused
     */
    private function refuseActivePdf(string $bytes): void
    {
        $decoded = (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', fn (array $m): string => chr((int) hexdec($m[1])), $bytes);

        foreach (['/JavaScript', '/JS', '/Launch', '/EmbeddedFile', '/OpenAction', '/RichMedia'] as $name) {
            if (preg_match('/'.preg_quote($name, '/').'(?![A-Za-z0-9])/', $decoded) === 1) {
                throw new DocumentRefused('That PDF carries a script, a launch action or a hidden file, so it was refused. Print it to a new PDF and attach that.');
            }
        }
    }

    /**
     * @return array{content: string, mime: string, extension: string}
     *
     * @throws DocumentRefused
     */
    private function office(string $path, string $bytes): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new DocumentRefused('That file could not be read as a Word or Excel file.');
        }

        try {
            if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_PARTS) {
                throw new DocumentRefused('That Word or Excel file is not in a form that can be accepted.');
            }

            $names = [];
            $unpacked = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                $unpacked += (int) ($stat['size'] ?? 0);

                if ($name === '' || str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\')) {
                    throw new DocumentRefused('That Word or Excel file is not in a form that can be accepted.');
                }

                $names[strtolower($name)] = true;
            }

            if ($unpacked > self::MAX_UNPACKED) {
                throw new DocumentRefused('That Word or Excel file unpacks to far more than its size suggests, so it was refused.');
            }

            // The sizes a zip declares can lie. Count what each part really inflates to, and stop at the cap (EA round 2).
            $really = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stream = $zip->getStream((string) $zip->getNameIndex($i));

                if ($stream === false) {
                    continue;
                }

                while (! feof($stream)) {
                    $really += strlen((string) fread($stream, 1048576));

                    if ($really > self::MAX_UNPACKED) {
                        fclose($stream);

                        throw new DocumentRefused('That Word or Excel file unpacks to far more than its size suggests, so it was refused.');
                    }
                }

                fclose($stream);
            }

            foreach (array_keys($names) as $name) {
                if (str_contains($name, 'vbaproject') || str_ends_with($name, '.exe') || str_ends_with($name, '.dll') || str_contains($name, 'activex') || str_contains($name, '/embeddings/')) {
                    throw new DocumentRefused('That file carries macros or embedded programs, so it was refused. Save a copy without them.');
                }
            }

            if (! isset($names['[content_types].xml'])) {
                throw new DocumentRefused('That is not a Word or Excel file.');
            }

            $types = (string) $zip->getFromName('[Content_Types].xml');

            if (str_contains(strtolower($types), 'macroenabled')) {
                throw new DocumentRefused('That file is macro-enabled, so it was refused. Save a copy as a plain .docx or .xlsx.');
            }

            if (isset($names['word/document.xml'])) {
                return ['content' => $bytes, 'mime' => self::WORD, 'extension' => 'docx'];
            }

            if (isset($names['xl/workbook.xml'])) {
                return ['content' => $bytes, 'mime' => self::EXCEL, 'extension' => 'xlsx'];
            }
        } finally {
            $zip->close();
        }

        throw new DocumentRefused('Only Word (.docx) and Excel (.xlsx) files can be attached from that family of formats.');
    }
}
