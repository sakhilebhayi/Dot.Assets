<?php

namespace Tests\Support;

use Carbon\CarbonImmutable;
use ZipArchive;

/**
 * Builds small real .xlsx files for the import tests: shared strings, inline strings, numbers, dates (with a date style), formula cells that carry a saved
 * value, error cells, several sheets (one hidden), and extra parts a test may add (macros, a document type, a huge part).
 *
 * A cell is a scalar (string => shared string, int or float => number), or an array: ['date' => '2025-03-31'], ['formula' => 'A1+1', 'value' => 5],
 * ['inline' => 'text'], ['error' => '#N/A'], ['bool' => true].
 */
final class XlsxBuilder
{
    /**
     * @param  array<string, list<list<mixed>>>  $sheets  sheet name => rows of cells
     * @param  array{hidden?: list<string>, extra?: array<string, string>, date1904?: bool}  $options
     */
    public static function make(string $path, array $sheets, array $options = []): string
    {
        $shared = [];
        $sheetXml = [];

        foreach (array_values($sheets) as $n => $rows) {
            $out = '';

            foreach ($rows as $r => $cells) {
                $out .= '<row r="'.($r + 1).'">';

                foreach (array_values($cells) as $c => $cell) {
                    $ref = self::column($c).($r + 1);

                    if ($cell === null || $cell === '') {
                        continue;
                    }

                    $out .= match (true) {
                        is_int($cell) || is_float($cell) => '<c r="'.$ref.'"><v>'.$cell.'</v></c>',
                        is_string($cell) => '<c r="'.$ref.'" t="s"><v>'.self::share($shared, $cell).'</v></c>',
                        isset($cell['date']) => '<c r="'.$ref.'" s="1"><v>'.self::serial($cell['date'], (bool) ($options['date1904'] ?? false)).'</v></c>',
                        isset($cell['formula']) => '<c r="'.$ref.'"><f>'.htmlspecialchars($cell['formula']).'</f><v>'.$cell['value'].'</v></c>',
                        isset($cell['inline']) => '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($cell['inline']).'</t></is></c>',
                        isset($cell['error']) => '<c r="'.$ref.'" t="e"><v>'.$cell['error'].'</v></c>',
                        isset($cell['bool']) => '<c r="'.$ref.'" t="b"><v>'.($cell['bool'] ? 1 : 0).'</v></c>',
                        default => '',
                    };
                }

                $out .= '</row>';
            }

            $sheetXml[$n + 1] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$out.'</sheetData></worksheet>';
        }

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $types = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>';
        $zip->addFromString('[Content_Types].xml', $types);
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="officeDocument" Target="xl/workbook.xml"/></Relationships>');

        $sheetTags = '';
        $rels = '';

        foreach (array_keys($sheets) as $n => $name) {
            $hidden = in_array($name, $options['hidden'] ?? [], true) ? ' state="hidden"' : '';
            $sheetTags .= '<sheet name="'.htmlspecialchars($name).'" sheetId="'.($n + 1).'"'.$hidden.' r:id="rId'.($n + 1).'"/>';
            $rels .= '<Relationship Id="rId'.($n + 1).'" Type="worksheet" Target="worksheets/sheet'.($n + 1).'.xml"/>';
            $zip->addFromString('xl/worksheets/sheet'.($n + 1).'.xml', $sheetXml[$n + 1]);
        }

        $date1904 = ($options['date1904'] ?? false) ? '<workbookPr date1904="1"/>' : '';
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'.$date1904.'<sheets>'.$sheetTags.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>');

        $strings = '';

        foreach ($shared as $text) {
            $strings .= '<si><t xml:space="preserve">'.htmlspecialchars($text).'</t></si>';
        }

        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($shared).'" uniqueCount="'.count($shared).'">'.$strings.'</sst>');

        foreach (($options['extra'] ?? []) as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return $path;
    }

    /** @param  list<string>  $shared */
    private static function share(array &$shared, string $text): int
    {
        $at = array_search($text, $shared, true);

        if ($at === false) {
            $shared[] = $text;

            return count($shared) - 1;
        }

        return (int) $at;
    }

    private static function column(int $index): string
    {
        $name = '';

        for ($n = $index; $n >= 0; $n = intdiv($n, 26) - 1) {
            $name = chr(65 + $n % 26).$name;
        }

        return $name;
    }

    private static function serial(string $date, bool $date1904): int
    {
        $base = $date1904 ? '1904-01-01' : '1899-12-30';

        return (int) CarbonImmutable::parse($base)->diffInDays(CarbonImmutable::parse($date));
    }
}
