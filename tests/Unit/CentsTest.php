<?php

namespace Tests\Unit;

use App\Support\Cents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CentsTest extends TestCase
{
    /** @return array<string, array{0: ?string, 1: ?int}> */
    public static function amounts(): array
    {
        return [
            'whole' => ['1500', 150000], 'decimal point' => ['1234.56', 123456], 'decimal comma' => ['1234,56', 123456], 'one decimal' => ['12.5', 1250],
            'thousands spaces' => ['12 500.50', 1250050], 'thousands commas' => ['R1,234,567.89', 123456789], 'thousands only' => ['1,500', 150000],
            'zero' => ['0', 0], 'empty' => ['', null], 'null' => [null, null], 'words' => ['abc', null], 'too large' => ['1234567890123', null],
            // Round 3 review F6: these used to be read wrongly and silently.
            'minus sign' => ['-100', null], 'minus after the digits' => ['100-', null], 'brackets' => ['(250.00)', null], 'exponent' => ['1e5', null], 'upper exponent' => ['1E5', null],
            'three decimals' => ['1500.555', null], 'leading zero group' => ['0.001', null], 'broken grouping' => ['12,34,567', null], 'mixed marks, wrong side' => ['1,234.567', null],
            'no whole part' => ['.5', null], 'trailing mark' => ['100.', null], 'four digits after a mark' => ['1,2345', null], 'two marks of the same kind with a decimal' => ['1.234.56', null],
            'only a mark' => ['.', null], 'letters inside' => ['12a5', null], 'a second currency word' => ['R R 5', null], 'percent' => ['5%', null], 'plus sign' => ['+5', null],
            'both marks, dot is the decimal' => ['1,234.5', 123450], 'both marks, comma is the decimal' => ['1.234,56', 123456], 'several thousands marks' => ['1.234.567', 123456700],
            'currency word' => ['ZAR 99', 9900], 'dollar' => ['$5.25', 525], 'no-break space' => ["1\u{00A0}234,5", 123450], 'comma decimal one digit' => ['1,5', 150],
            'padded' => ['  42 ', 4200], 'decimal below one' => ['0.5', 50], 'twelve digits' => ['999999999999', 99999999999900],
        ];
    }

    #[DataProvider('amounts')]
    public function test_it_reads_what_people_type(?string $input, ?int $cents): void
    {
        $this->assertSame($cents, Cents::parse($input));
    }

    public function test_plain_round_trips(): void
    {
        $this->assertSame('12500.00', Cents::plain(1250000));
        $this->assertSame(1250000, Cents::parse(Cents::plain(1250000)));
    }
}
