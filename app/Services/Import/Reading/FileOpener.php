<?php

declare(strict_types=1);

namespace App\Services\Import\Reading;

/** Decides what a file really is (by its first bytes, not its name) and opens the right reader. */
class FileOpener
{
    /** @return 'csv'|'xlsx' */
    public static function sniff(string $path, string $originalName): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $head = (string) file_get_contents($path, false, null, 0, 8192);

        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) {
            throw new ImportFileException('This is an old .xls workbook. Save it as .xlsx or CSV and upload that.');
        }

        $isZip = str_starts_with($head, "PK\x03\x04");

        if ($isZip) {
            if (! in_array($extension, ['xlsx'], true)) {
                throw new ImportFileException($extension === 'xlsm' || $extension === 'xlsb'
                    ? 'Workbooks with macros or in the binary format are not accepted. Save it as .xlsx or CSV and upload that.'
                    : 'This file is a zip archive, not a spreadsheet. Upload an .xlsx or CSV file.');
            }

            return 'xlsx';
        }

        if (in_array($extension, ['xlsx', 'xlsm', 'xlsb', 'xls'], true)) {
            throw new ImportFileException('The file says it is a workbook but it is not one. Upload a real .xlsx or a CSV file.');
        }

        if (! in_array($extension, ['csv', 'txt', 'tsv'], true)) {
            throw new ImportFileException('Only .xlsx and CSV files can be imported.');
        }

        if (str_contains($head, "\0") || str_starts_with($head, '%PDF') || str_starts_with($head, 'MZ') || str_starts_with($head, "\x7FELF") || str_starts_with($head, '<?php')) {
            throw new ImportFileException('The file is not a text file. Upload a CSV or an .xlsx workbook.');
        }

        return 'csv';
    }

    public static function open(string $path, string $originalName, ?string $sheet = null): TableReader
    {
        return self::sniff($path, $originalName) === 'xlsx' ? new XlsxReader($path, $sheet) : new CsvReader($path);
    }
}
