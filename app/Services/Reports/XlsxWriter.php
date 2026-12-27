<?php

declare(strict_types=1);

namespace App\Services\Reports;

use RuntimeException;
use ZipArchive;

/**
 * A small, safe .xlsx writer. It writes plain values only: every text cell is an inline string (never a formula, and a text that would read as one gets
 * the same apostrophe the CSV export uses), numbers are numbers, and control characters that XML cannot hold are dropped. The sheet is written to a
 * temporary file a row at a time, so a 50,000-row export never holds the rows in memory.
 */
final class XlsxWriter
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<list<int|float|string>>  $rows
     * @return int the number of data rows written
     */
    public static function write(string $path, string $sheetName, array $headers, iterable $rows): int
    {
        $sheetFile = tempnam(sys_get_temp_dir(), 'xlsx');

        if ($sheetFile === false) {
            throw new RuntimeException('No temporary file could be made.');
        }

        $handle = fopen($sheetFile, 'w');

        if ($handle === false) {
            throw new RuntimeException('The temporary file could not be opened.');
        }

        fwrite($handle, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
        fwrite($handle, self::row($headers, true));
        $count = 0;

        foreach ($rows as $row) {
            fwrite($handle, self::row($row, false));
            $count++;
        }

        fwrite($handle, '</sheetData></worksheet>');
        fclose($handle);

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($sheetFile);
            throw new RuntimeException('The workbook could not be created.');
        }

        $name = self::sheetName($sheetName);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.self::escape($name).'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>');
        $zip->addFile($sheetFile, 'xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($sheetFile);

        return $count;
    }

    /** A cell a spreadsheet would read as a formula (starts with = + - @ tab or CR) gets an apostrophe in front, unless it is a plain number. */
    public static function guard(string $cell): string
    {
        if ($cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! is_numeric($cell)) {
            return "'".$cell;
        }

        return $cell;
    }

    /** @param  list<int|float|string>  $cells */
    private static function row(array $cells, bool $bold): string
    {
        $xml = '<row>';

        foreach ($cells as $cell) {
            if (is_int($cell) || is_float($cell)) {
                $xml .= '<c><v>'.(is_float($cell) ? rtrim(rtrim(number_format($cell, 6, '.', ''), '0'), '.') : $cell).'</v></c>';
            } else {
                $xml .= '<c t="inlineStr"'.($bold ? ' s="1"' : '').'><is><t xml:space="preserve">'.self::escape(self::guard((string) $cell)).'</t></is></c>';
            }
        }

        return $xml.'</row>';
    }

    private static function escape(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function sheetName(string $name): string
    {
        $name = trim((string) preg_replace('/[\[\]:*?\/\\\\]/', ' ', $name));

        return $name === '' ? 'Report' : mb_substr($name, 0, 31);
    }
}
