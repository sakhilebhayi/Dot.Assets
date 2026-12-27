<?php

namespace Tests\Unit;

use App\Services\Reconciliation\Similarity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Round 3 review: the amount score falls in a straight line from 100 (inside the tolerance) to 0 at about eleven percent apart (the difference as a share of the larger amount reaches one tenth of the score range), and the line is pinned here. */
class SimilarityAmountTest extends TestCase
{
    /** @return array<string, array{0: int, 1: int, 2: int, 3: int, 4: int}> a, b, tolerance cents, tolerance basis points, score */
    public static function pairs(): array
    {
        return [
            'identical' => [100000, 100000, 0, 0, 100],
            'inside the cent tolerance' => [100000, 100050, 100, 0, 100],
            'inside the basis-point tolerance' => [100000, 100500, 0, 100, 100],
            'one percent apart, no tolerance' => [100000, 101000, 0, 0, 90],
            'two and a half percent apart' => [100000, 102500, 0, 0, 76],
            'five percent apart' => [100000, 105000, 0, 0, 52],
            'nine percent apart' => [100000, 109000, 0, 0, 17],
            'ten percent apart' => [100000, 110000, 0, 0, 9],
            'about eleven percent apart' => [100000, 112500, 0, 0, 0],
            'far apart' => [100000, 500000, 0, 0, 0],
            'order does not matter' => [105000, 100000, 0, 0, 52],
            'tiny base, one cent apart' => [100, 101, 0, 0, 90],
            'zero against a little' => [0, 50, 0, 0, 0],
            'both zero' => [0, 0, 0, 0, 100],
            'just outside the cent tolerance' => [100000, 100101, 100, 0, 99],
        ];
    }

    #[DataProvider('pairs')]
    public function test_the_score(int $a, int $b, int $toleranceCents, int $toleranceBp, int $score): void
    {
        $this->assertSame($score, Similarity::amount($a, $b, $toleranceCents, $toleranceBp));
    }

    public function test_the_score_never_rises_as_the_amounts_move_apart(): void
    {
        $last = 101;

        for ($difference = 0; $difference <= 12000; $difference += 250) {
            $score = Similarity::amount(100000, 100000 + $difference, 0, 0);
            $this->assertLessThanOrEqual($last, $score);
            $last = $score;
        }

        $this->assertSame(0, $last);
    }
}
