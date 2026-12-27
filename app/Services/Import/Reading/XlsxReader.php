<?php

declare(strict_types=1);

namespace App\Services\Import\Reading;

use Generator;
use XMLReader;
use ZipArchive;

/**
 * An .xlsx workbook, read as a stream from the zip. Never evaluates anything: a formula cell is read as the value Excel saved with it, and counted so the
 * person is told. Refuses macros (.xlsm), encrypted workbooks, a workbook that unpacks past the limits (a zip bomb), and XML that declares a DOCTYPE or
 * entities (external entity attacks). Dates are recognised from the cell's number format and returned as YYYY-MM-DD.
 */
class XlsxReader implements TableReader
{
    /** @var list<string>|null */
    private ?array $headers = null;

    private int $headerRow = 0;

    private int $formulas = 0;

    private int $errorCells = 0;

    private bool $date1904 = false;

    private string $sheetPath = '';

    /** @var list<string> */
    private array $shared = [];

    /** @var array<int, bool> style index => is a date format */
    private array $dateStyles = [];

    private int $maxColumns;

    private int $maxCell;

    /** @var list<string> */
    private array $sheetNames = [];

    private ?string $tempFile = null;

    public function __construct(private readonly string $path, private readonly ?string $sheet = null)
    {
        $this->maxColumns = (int) config('assets.import.max_columns', 120);
        $this->maxCell = (int) config('assets.import.max_cell_chars', 2000);
        $this->prepare();
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    /** @return list<string> the visible sheet names, so the person can choose one */
    public function sheetNames(): array
    {
        return $this->sheetNames;
    }

    public function headers(): array
    {
        return $this->headers ?? [];
    }

    public function notes(): array
    {
        $notes = [];

        if ($this->formulas > 0) {
            $notes[] = $this->formulas.' cell'.($this->formulas === 1 ? ' holds' : 's hold').' a formula. The value Excel last saved was read; nothing was calculated.';
        }

        if ($this->errorCells > 0) {
            $notes[] = $this->errorCells.' cell'.($this->errorCells === 1 ? ' shows' : 's show').' an Excel error such as #N/A and was read as empty.';
        }

        return $notes;
    }

    public function rows(): Generator
    {
        $zip = $this->zip();
        $file = $this->unpack($zip, $this->sheetPath);
        $xml = $this->xml($file);

        try {
            while ($xml->read()) {
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->name !== 'row') {
                    continue;
                }

                $number = (int) ($xml->getAttribute('r') ?? 0);
                $cells = $this->readRow($xml);

                if ($number <= $this->headerRow || $this->blank($cells)) {
                    continue;
                }

                yield $number => $cells;
            }
        } finally {
            $xml->close();
            $zip->close();
            $this->cleanup();
        }
    }

    private function prepare(): void
    {
        $zip = $this->zip();

        try {
            $this->guard($zip);

            $book = $this->xmlString($this->entry($zip, 'xl/workbook.xml'));
            $rels = $this->xmlString($this->entry($zip, 'xl/_rels/workbook.xml.rels'));

            $targets = [];
            $reader = $this->xml($rels, true);

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'Relationship') {
                    $targets[(string) $reader->getAttribute('Id')] = (string) $reader->getAttribute('Target');
                }
            }

            $reader->close();

            $sheets = [];
            $reader = $this->xml($book, true);

            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }

                if ($reader->name === 'workbookPr') {
                    $this->date1904 = in_array($reader->getAttribute('date1904'), ['1', 'true'], true);
                }

                if ($reader->name === 'sheet') {
                    $sheets[] = [
                        'name' => (string) $reader->getAttribute('name'),
                        'rid' => (string) $reader->getAttribute('r:id'),
                        'hidden' => in_array($reader->getAttribute('state'), ['hidden', 'veryHidden'], true),
                    ];
                }
            }

            $reader->close();

            $visible = array_values(array_filter($sheets, fn ($s) => ! $s['hidden']));
            $this->sheetNames = array_map(fn ($s) => $s['name'], $visible);

            if ($visible === []) {
                throw new ImportFileException('The workbook has no visible sheet.');
            }

            $chosen = $this->sheet !== null && $this->sheet !== ''
                ? collect($visible)->first(fn ($s) => $s['name'] === $this->sheet)
                : $visible[0];

            if ($chosen === null) {
                throw new ImportFileException('The workbook has no sheet called "'.$this->sheet.'".');
            }

            $target = $targets[$chosen['rid']] ?? null;

            if ($target === null) {
                throw new ImportFileException('The workbook is damaged: a sheet points nowhere.');
            }

            $this->sheetPath = $this->resolve($target);
            $this->loadStyles($zip);
            $this->loadShared($zip);
            $this->findHeader($zip);
        } finally {
            $zip->close();
        }
    }

    private function zip(): ZipArchive
    {
        $zip = new ZipArchive;

        if ($zip->open($this->path, ZipArchive::RDONLY) !== true) {
            throw new ImportFileException('The workbook could not be opened. It may be damaged or protected with a password.');
        }

        return $zip;
    }

    private function guard(ZipArchive $zip): void
    {
        if ($zip->numFiles > (int) config('assets.import.xlsx_max_entries', 300)) {
            throw new ImportFileException('The workbook holds too many parts to be an ordinary spreadsheet.');
        }

        $total = 0;
        $ratio = (int) config('assets.import.xlsx_max_ratio', 200);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if ($stat === false) {
                throw new ImportFileException('The workbook is damaged.');
            }

            $name = (string) $stat['name'];

            if (str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\')) {
                throw new ImportFileException('The workbook holds a part with an unsafe name.');
            }

            if (stripos($name, 'vbaProject') !== false) {
                throw new ImportFileException('The workbook contains macros. Save it as a plain .xlsx or as CSV and upload that.');
            }

            if ($name === 'EncryptedPackage' || $name === 'EncryptionInfo') {
                throw new ImportFileException('The workbook is protected with a password. Remove the password and upload it again.');
            }

            $size = (int) $stat['size'];
            $packed = max(1, (int) $stat['comp_size']);
            $total += $size;

            if ($size > 1048576 && intdiv($size, $packed) > $ratio) {
                throw new ImportFileException('The workbook unpacks far larger than it is. It was refused.');
            }
        }

        if ($total > (int) config('assets.import.xlsx_max_unpacked_bytes', 300 * 1024 * 1024)) {
            throw new ImportFileException('The workbook unpacks to more than '.round((int) config('assets.import.xlsx_max_unpacked_bytes') / 1048576).' MB. Split it into smaller files.');
        }

        if ($zip->locateName('[Content_Types].xml') === false || $zip->locateName('xl/workbook.xml') === false) {
            throw new ImportFileException('This is not an Excel workbook.');
        }
    }

    private function entry(ZipArchive $zip, string $name): string
    {
        $index = $zip->locateName($name);

        if ($index === false) {
            throw new ImportFileException('The workbook is damaged: "'.$name.'" is missing.');
        }

        $stat = $zip->statIndex($index);
        $limit = 64 * 1024 * 1024;

        if ($stat === false || (int) $stat['size'] > $limit) {
            throw new ImportFileException('The workbook holds a part that is too large.');
        }

        return (string) $zip->getFromIndex($index);
    }

    /** Copy one part out to a temporary file, capped, so an XMLReader can stream it. */
    private function unpack(ZipArchive $zip, string $name): string
    {
        $stream = $zip->getStream($name);

        if ($stream === false) {
            throw new ImportFileException('The workbook is damaged: "'.$name.'" is missing.');
        }

        $this->cleanup();
        $this->tempFile = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $out = fopen($this->tempFile, 'wb');
        $cap = (int) config('assets.import.xlsx_max_unpacked_bytes', 300 * 1024 * 1024);
        $copied = 0;

        while (! feof($stream)) {
            $chunk = (string) fread($stream, 1048576);
            $copied += strlen($chunk);

            if ($copied > $cap) {
                fclose($stream);
                fclose($out);
                $this->cleanup();

                throw new ImportFileException('The sheet unpacks to more than the allowed size.');
            }

            fwrite($out, $chunk);
        }

        fclose($stream);
        fclose($out);

        return $this->tempFile;
    }

    private function cleanup(): void
    {
        if ($this->tempFile !== null && is_file($this->tempFile)) {
            @unlink($this->tempFile);
        }

        $this->tempFile = null;
    }

    private function resolve(string $target): string
    {
        $target = ltrim($target, '/');

        return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
    }

    private function xmlString(string $xml): string
    {
        // No document type, no entities: the usual doors for reading other files or exploding memory.
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', substr($xml, 0, 4096)) === 1 || stripos($xml, '<!ENTITY') !== false) {
            throw new ImportFileException('The workbook contains unsafe XML and was refused.');
        }

        return $xml;
    }

    /** An XMLReader over a string (when $isString) or over a file on disk. */
    private function xml(string $source, bool $isString = false): XMLReader
    {
        $reader = new XMLReader;
        $options = LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT;

        if ($isString) {
            $ok = $reader->XML($source, 'UTF-8', $options);
        } else {
            $head = (string) file_get_contents($source, false, null, 0, 4096);
            $this->xmlString($head);
            $ok = $reader->open($source, 'UTF-8', $options);
        }

        if ($ok === false) {
            throw new ImportFileException('The workbook is damaged: a part is not valid XML.');
        }

        return $reader;
    }

    private function loadStyles(ZipArchive $zip): void
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return;
        }

        $reader = $this->xml($this->xmlString($this->entry($zip, 'xl/styles.xml')), true);
        $custom = [];
        $inCellXfs = false;
        $index = 0;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'numFmt') {
                $custom[(int) $reader->getAttribute('numFmtId')] = (string) $reader->getAttribute('formatCode');
            }

            if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'cellXfs') {
                $inCellXfs = true;

                continue;
            }

            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'cellXfs') {
                $inCellXfs = false;
            }

            if ($inCellXfs && $reader->nodeType === XMLReader::ELEMENT && $reader->name === 'xf') {
                $id = (int) $reader->getAttribute('numFmtId');
                $this->dateStyles[$index++] = $this->isDateFormat($id, $custom[$id] ?? null);
            }
        }

        $reader->close();
    }

    private function isDateFormat(int $id, ?string $code): bool
    {
        if (($id >= 14 && $id <= 22) || ($id >= 27 && $id <= 36) || ($id >= 45 && $id <= 47) || ($id >= 50 && $id <= 58)) {
            return true;
        }

        if ($code === null) {
            return false;
        }

        $code = (string) preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', $code);

        return preg_match('/[ymdhs]/i', $code) === 1;
    }

    private function loadShared(ZipArchive $zip): void
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return;
        }

        $file = $this->unpack($zip, 'xl/sharedStrings.xml');
        $reader = $this->xml($file);
        $max = (int) config('assets.import.xlsx_max_shared_strings', 600000);
        $text = null;
        $phonetic = null;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'si') {
                $text = '';
                $phonetic = null;

                if ($reader->isEmptyElement) {
                    $this->shared[] = '';
                    $text = null;
                }

                continue;
            }

            // Phonetic hints (rPh) are not part of the value: ignore the text inside them.
            if ($text !== null && $reader->nodeType === XMLReader::ELEMENT && $reader->name === 'rPh' && ! $reader->isEmptyElement) {
                $phonetic = $reader->depth;

                continue;
            }

            if ($phonetic !== null && $reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'rPh' && $reader->depth === $phonetic) {
                $phonetic = null;

                continue;
            }

            if ($text !== null && $phonetic === null && $reader->nodeType === XMLReader::ELEMENT && $reader->name === 't') {
                $text .= $reader->readString();

                continue;
            }

            if ($text !== null && $reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'si') {
                $this->shared[] = mb_substr($text, 0, $this->maxCell + 1);
                $text = null;

                if (count($this->shared) > $max) {
                    $reader->close();
                    $this->cleanup();

                    throw new ImportFileException('The workbook holds too many distinct text values.');
                }
            }
        }

        $reader->close();
        $this->cleanup();
    }

    /** Read just far enough to find the header row (the first row with anything in it). */
    private function findHeader(ZipArchive $zip): void
    {
        $file = $this->unpack($zip, $this->sheetPath);
        $xml = $this->xml($file);
        $seen = 0;

        try {
            while ($xml->read()) {
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->name !== 'row') {
                    continue;
                }

                $number = (int) ($xml->getAttribute('r') ?? 0);
                $cells = $this->readRow($xml);

                if ($this->blank($cells)) {
                    if (++$seen > 20) {
                        break;
                    }

                    continue;
                }

                $this->headerRow = $number;
                $this->headers = array_map(fn (string $h) => trim($h), $cells);
                $this->formulas = 0;
                $this->errorCells = 0;

                return;
            }
        } finally {
            $xml->close();
            $this->cleanup();
        }

        throw new ImportFileException('The sheet is empty: there is no header row.');
    }

    /** @return list<string> */
    private function readRow(XMLReader $xml): array
    {
        $cells = [];
        $depth = $xml->depth;

        if ($xml->isEmptyElement) {
            return [];
        }

        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->name === 'row' && $xml->depth === $depth) {
                break;
            }

            if ($xml->nodeType !== XMLReader::ELEMENT || $xml->name !== 'c') {
                continue;
            }

            $ref = (string) $xml->getAttribute('r');
            $type = (string) $xml->getAttribute('t');
            $style = (int) $xml->getAttribute('s');
            $column = $this->columnIndex($ref);

            if ($column >= $this->maxColumns) {
                throw new ImportFileException('The sheet has more than '.$this->maxColumns.' columns. This does not look like a register.');
            }

            $value = $this->readCell($xml, $type, $style);

            if (mb_strlen($value) > $this->maxCell) {
                throw new ImportFileException('Cell '.$ref.' holds more than '.$this->maxCell.' characters. This does not look like a register.');
            }

            while (count($cells) < $column) {
                $cells[] = '';
            }

            $cells[$column] = $value;
        }

        return array_values($cells);
    }

    private function readCell(XMLReader $xml, string $type, int $style): string
    {
        if ($xml->isEmptyElement) {
            return '';
        }

        $depth = $xml->depth;
        $value = '';
        $inline = '';
        $hasFormula = false;

        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->name === 'c' && $xml->depth === $depth) {
                break;
            }

            if ($xml->nodeType !== XMLReader::ELEMENT) {
                continue;
            }

            if ($xml->name === 'f') {
                // The formula's own text is a text node, which the loop ignores; only its saved value (<v>) is read.
                $hasFormula = true;

                continue;
            }

            if ($xml->name === 'v') {
                $value = $xml->readString();
            }

            if ($xml->name === 't' && $type === 'inlineStr') {
                $inline .= $xml->readString();
            }
        }

        if ($hasFormula) {
            $this->formulas++;
        }

        return match ($type) {
            's' => $this->shared[(int) $value] ?? '',
            'inlineStr' => $inline,
            'str' => $value,
            'b' => $value === '1' ? 'TRUE' : 'FALSE',
            'e' => $this->errorCell(),
            'd' => substr($value, 0, 10),
            default => $this->number($value, $style),
        };
    }

    private function errorCell(): string
    {
        $this->errorCells++;

        return '';
    }

    private function number(string $value, int $style): string
    {
        $value = trim($value);

        if ($value === '' || ! is_numeric($value)) {
            return $value;
        }

        if (($this->dateStyles[$style] ?? false) === true) {
            $serial = (float) $value;

            if ($serial >= 1 && $serial < 2958466) {
                return $this->serialToDate($serial);
            }
        }

        if (stripos($value, 'e') !== false) {
            return rtrim(rtrim(sprintf('%.10F', (float) $value), '0'), '.');
        }

        return $value;
    }

    private function serialToDate(float $serial): string
    {
        $days = (int) floor($serial);
        $base = $this->date1904 ? '1904-01-01' : '1899-12-30';

        // Excel's 1900 system believes 1900 was a leap year: serials from 61 on are counted from 1899-12-30, 1 to 59 from 1899-12-31.
        if (! $this->date1904 && $days < 60) {
            $base = '1899-12-31';
        }

        return date('Y-m-d', (int) strtotime($base.' +'.$days.' days'));
    }

    /** "C7" => 2 */
    private function columnIndex(string $ref): int
    {
        if (preg_match('/^([A-Z]+)/i', $ref, $m) !== 1) {
            return 0;
        }

        $n = 0;

        foreach (str_split(strtoupper($m[1])) as $letter) {
            $n = $n * 26 + (ord($letter) - 64);
        }

        return $n - 1;
    }

    /** @param  list<string>  $cells */
    private function blank(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
