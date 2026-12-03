<?php

namespace Tests\Feature\Import;

use App\Services\Import\Reading\CsvReader;
use App\Services\Import\Reading\FileOpener;
use App\Services\Import\Reading\ImportFileException;
use App\Services\Import\Reading\XlsxReader;
use Tests\Support\XlsxBuilder;
use Tests\TestCase;

/** The two readers and the sniffing in front of them: what is accepted, what each cell becomes, and what is refused before anything is read into the database. */
class ReadersTest extends TestCase
{
    private function tmp(string $content, string $ext = 'csv'): string
    {
        $path = tempnam(sys_get_temp_dir(), 'imp').'.'.$ext;
        file_put_contents($path, $content);

        return $path;
    }

    // ---- CSV -----------------------------------------------------------------------------------------------------

    public function test_a_csv_with_a_bom_semicolons_and_a_quoted_line_break_is_read_whole(): void
    {
        $reader = new CsvReader(base_path('tests/fixtures/imports/assets-semicolon-bom.csv'));

        $this->assertSame(['Asset number', 'Description', 'Acquisition cost'], $reader->headers());
        $this->assertSame(';', $reader->delimiter());

        $rows = iterator_to_array($reader->rows());

        $this->assertCount(2, $rows);
        $this->assertSame("Chair with\r\na line break", $rows[2][1]);
        $this->assertSame('1 200,50', $rows[2][2]);
    }

    public function test_blank_lines_are_skipped_but_row_numbers_still_count_them(): void
    {
        $reader = new CsvReader($this->tmp("a,b\n1,2\n\n,\n3,4\n"));

        $this->assertSame([2, 5], array_keys(iterator_to_array($reader->rows())));
    }

    public function test_a_windows_1252_file_is_converted_and_the_person_is_told(): void
    {
        $reader = new CsvReader($this->tmp("Naam,Waarde\nCaf\xE9,1\n"));

        $rows = iterator_to_array($reader->rows());

        $this->assertSame('Café', $rows[2][0]);
        $this->assertNotEmpty($reader->notes());
    }

    public function test_a_tab_or_pipe_separated_file_is_recognised(): void
    {
        $this->assertSame("\t", (new CsvReader($this->tmp("a\tb\tc\n1\t2\t3\n")))->delimiter());
        $this->assertSame('|', (new CsvReader($this->tmp("a|b|c\n1|2|3\n")))->delimiter());
    }

    public function test_a_huge_cell_refuses_the_file(): void
    {
        $reader = new CsvReader($this->tmp("a,b\n".str_repeat('x', 5000).",2\n"));

        $this->expectException(ImportFileException::class);
        iterator_to_array($reader->rows());
    }

    public function test_an_empty_file_has_no_header(): void
    {
        $this->expectException(ImportFileException::class);
        new CsvReader($this->tmp(''));
    }

    public function test_too_many_columns_refuse_the_file(): void
    {
        $this->expectException(ImportFileException::class);
        new CsvReader($this->tmp(implode(',', range(1, 150))."\n1\n"));
    }

    // ---- sniffing ------------------------------------------------------------------------------------------------

    public function test_a_file_is_known_by_its_first_bytes_not_its_name(): void
    {
        $this->assertSame('csv', FileOpener::sniff($this->tmp("a,b\n1,2\n"), 'register.csv'));
        $this->assertSame('xlsx', FileOpener::sniff(XlsxBuilder::make($this->tmp('', 'xlsx'), ['S' => [['a']]]), 'register.xlsx'));
    }

    public function test_things_that_are_not_registers_are_refused(): void
    {
        $cases = [
            ['%PDF-1.4 not a csv', 'x.csv'],
            ["MZ\x90\x00 program", 'x.csv'],
            ["a,b\0\n1,2\n", 'x.csv'],
            ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1 old excel", 'x.xls'],
            ['<?php echo 1;', 'x.csv'],
            ["a,b\n1,2\n", 'x.exe'],
            ["a,b\n1,2\n", 'x.xlsx'],
        ];

        foreach ($cases as [$content, $name]) {
            try {
                FileOpener::sniff($this->tmp($content), $name);
                $this->fail("{$name} should have been refused");
            } catch (ImportFileException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_zip_called_csv_or_xlsm_is_refused(): void
    {
        $zip = XlsxBuilder::make($this->tmp('', 'xlsx'), ['S' => [['a']]]);

        foreach (['archive.csv', 'macro.xlsm', 'book.zip'] as $name) {
            try {
                FileOpener::sniff($zip, $name);
                $this->fail("{$name} should have been refused");
            } catch (ImportFileException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ---- XLSX ----------------------------------------------------------------------------------------------------

    public function test_an_xlsx_gives_text_numbers_dates_and_inline_strings_as_text(): void
    {
        $path = XlsxBuilder::make($this->tmp('', 'xlsx'), ['Assets' => [
            ['Asset number', 'Description', 'Cost', 'Acquired', 'Note'],
            ['A-1', 'Laptop', 15999.5, ['date' => '2025-03-31'], ['inline' => 'typed in']],
            ['A-2', 'Desk', 4500, ['date' => '2024-11-05'], ['bool' => true]],
        ]]);

        $reader = new XlsxReader($path);
        $rows = iterator_to_array($reader->rows());

        $this->assertSame(['Asset number', 'Description', 'Cost', 'Acquired', 'Note'], $reader->headers());
        $this->assertSame(['A-1', 'Laptop', '15999.5', '2025-03-31', 'typed in'], $rows[2]);
        $this->assertSame(['A-2', 'Desk', '4500', '2024-11-05', 'TRUE'], $rows[3]);
    }

    public function test_the_1904_date_system_is_honoured(): void
    {
        $path = XlsxBuilder::make($this->tmp('', 'xlsx'), ['S' => [['d'], [['date' => '2025-03-31']]]], ['date1904' => true]);

        $this->assertSame('2025-03-31', iterator_to_array((new XlsxReader($path))->rows())[2][0]);
    }

    public function test_a_formula_cell_is_read_as_its_saved_value_and_never_calculated(): void
    {
        $path = XlsxBuilder::make($this->tmp('', 'xlsx'), ['S' => [['Total'], [['formula' => 'SUM(1,2)+HYPERLINK("http://example.test")', 'value' => '42']], [['error' => '#N/A']]]]);

        $reader = new XlsxReader($path);
        $rows = iterator_to_array($reader->rows());

        $this->assertSame('42', $rows[2][0]);
        $this->assertCount(2, $reader->notes());
    }

    public function test_a_hidden_sheet_is_skipped_and_a_named_sheet_can_be_chosen(): void
    {
        $path = XlsxBuilder::make($this->tmp('', 'xlsx'), ['Hidden' => [['x'], ['no']], 'First' => [['a'], ['one']], 'Second' => [['b'], ['two']]], ['hidden' => ['Hidden']]);

        $first = new XlsxReader($path);
        $this->assertSame(['First', 'Second'], $first->sheetNames());
        $this->assertSame('one', iterator_to_array($first->rows())[2][0]);

        $second = new XlsxReader($path, 'Second');
        $this->assertSame(['b'], $second->headers());

        $this->expectException(ImportFileException::class);
        new XlsxReader($path, 'Nonsense');
    }

    public function test_blank_columns_in_the_middle_keep_their_place(): void
    {
        $path = XlsxBuilder::make($this->tmp('', 'xlsx'), ['S' => [['a', 'b', 'c'], ['1', null, '3']]]);

        $this->assertSame(['1', '', '3'], iterator_to_array((new XlsxReader($path))->rows())[2]);
    }

    public function test_macros_a_document_type_and_a_zip_bomb_are_refused(): void
    {
        $refused = [
            'macros' => ['extra' => ['xl/vbaProject.bin' => 'binary']],
            'doctype' => ['extra' => ['xl/sharedStrings.xml' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><sst><si><t>&a;</t></si></sst>']],
            'password' => ['extra' => ['EncryptedPackage' => 'x']],
            'bomb' => ['extra' => ['xl/worksheets/sheet9.xml' => str_repeat('0', 40 * 1024 * 1024)]],
        ];

        foreach ($refused as $name => $options) {
            $path = XlsxBuilder::make($this->tmp('', 'xlsx'), ['S' => [['a'], ['b']]], $options);

            try {
                new XlsxReader($path);
                $this->fail("{$name} should have been refused");
            } catch (ImportFileException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_file_that_is_not_a_workbook_is_refused(): void
    {
        $zip = new \ZipArchive;
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('hello.txt', 'hi');
        $zip->close();

        $this->expectException(ImportFileException::class);
        new XlsxReader($path);
    }
}
