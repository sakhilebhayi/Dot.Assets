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
