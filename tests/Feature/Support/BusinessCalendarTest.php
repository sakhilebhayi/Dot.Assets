<?php

namespace Tests\Feature\Support;

use App\Services\Support\BusinessCalendar;
use App\Services\Support\ContinuousCalendar;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The calendar arithmetic with no database and no framework: support hours 08:30 to 16:30 Monday to Friday in Johannesburg, with 16 and 25 December closed.
 * 7 December 2026 is a Monday. Times are written as the desk's wall clock.
 */
class BusinessCalendarTest extends TestCase
{
    private const TZ = 'Africa/Johannesburg';

    private function calendar(): BusinessCalendar
    {
        return new BusinessCalendar([1, 2, 3, 4, 5], 8 * 60 + 30, 16 * 60 + 30, self::TZ, ['2026-12-16', '2026-12-25']);
    }

    private function at(string $when): CarbonImmutable
    {
        return CarbonImmutable::parse($when, self::TZ);
    }

    /** @return array<string, array{string, int, string}> */
    public static function additions(): array
    {
        return [
            'inside the day' => ['2026-12-07 10:00', 60, '2026-12-07 11:00'],
            'runs over the close to the next morning' => ['2026-12-07 15:30', 120, '2026-12-08 09:30'],
            'over a weekend' => ['2026-12-11 15:30', 120, '2026-12-14 09:30'],
            'started on a Saturday' => ['2026-12-12 10:00', 60, '2026-12-14 09:30'],
            'started on a Sunday' => ['2026-12-13 23:00', 30, '2026-12-14 09:00'],
            'started before the desk opens' => ['2026-12-07 07:00', 60, '2026-12-07 09:30'],
            'started after the desk closes' => ['2026-12-07 18:00', 60, '2026-12-08 09:30'],
            'exactly a working day' => ['2026-12-07 08:30', 480, '2026-12-07 16:30'],
            'one minute over a working day' => ['2026-12-07 08:30', 481, '2026-12-08 08:31'],
            'over a holiday' => ['2026-12-15 15:30', 120, '2026-12-17 09:30'],
            'over a holiday and a weekend' => ['2026-12-24 15:30', 120, '2026-12-28 09:30'],
            'two full days' => ['2026-12-07 08:30', 960, '2026-12-08 16:30'],
            'ending at the close, not the next opening' => ['2026-12-07 14:30', 120, '2026-12-07 16:30'],
            'nothing to add' => ['2026-12-07 10:00', 0, '2026-12-07 10:00'],
        ];
    }

    #[DataProvider('additions')]
    public function test_adding_working_minutes(string $from, int $minutes, string $expected): void
    {
        $this->assertSame($this->at($expected)->toIso8601String(), $this->calendar()->addMinutes($this->at($from), $minutes)->setTimezone(self::TZ)->toIso8601String());
    }

    /** @return array<string, array{string, string, int}> */
    public static function spans(): array
    {
        return [
            'inside a day' => ['2026-12-07 09:00', '2026-12-07 10:30', 90],
            'overnight' => ['2026-12-07 16:00', '2026-12-08 09:00', 60],
            'over a weekend' => ['2026-12-11 16:00', '2026-12-14 09:00', 60],
            'a whole day, midnight to midnight' => ['2026-12-07 00:00', '2026-12-07 23:59', 480],
            'only a weekend' => ['2026-12-12 10:00', '2026-12-13 20:00', 0],
            'over a holiday' => ['2026-12-15 16:00', '2026-12-17 09:00', 60],
            'a holiday alone' => ['2026-12-16 08:00', '2026-12-16 17:00', 0],
            'backwards' => ['2026-12-08 09:00', '2026-12-07 09:00', 0],
            'the same instant' => ['2026-12-07 09:00', '2026-12-07 09:00', 0],
            'a week' => ['2026-12-07 08:30', '2026-12-14 08:30', 5 * 480],
        ];
    }

    #[DataProvider('spans')]
    public function test_counting_working_minutes(string $from, string $to, int $expected): void
    {
        $this->assertSame($expected, $this->calendar()->minutesBetween($this->at($from), $this->at($to)));
    }

    public function test_adding_and_counting_agree(): void
    {
        $calendar = $this->calendar();

        foreach (['2026-12-07 08:30', '2026-12-07 13:17', '2026-12-11 16:00', '2026-12-14 08:30', '2026-12-15 12:00', '2026-12-24 09:00'] as $start) {
            foreach ([1, 59, 60, 479, 480, 481, 1000, 2400] as $minutes) {
                $end = $calendar->addMinutes($this->at($start), $minutes);
                $this->assertSame($minutes, $calendar->minutesBetween($this->at($start), $end), "{$start} + {$minutes}");
            }
        }
    }

    public function test_instants_in_utc_are_read_in_the_calendars_own_zone(): void
    {
        // 06:30 UTC is 08:30 in Johannesburg: the desk has just opened, so one working hour ends at 09:30 there (07:30 UTC).
        $end = $this->calendar()->addMinutes(CarbonImmutable::parse('2026-12-07 06:30', 'UTC'), 60);

        $this->assertSame('2026-12-07 07:30', $end->setTimezone('UTC')->format('Y-m-d H:i'));
    }

    public function test_a_calendar_with_no_working_days_does_not_loop(): void
    {
        $empty = new BusinessCalendar([], 8 * 60 + 30, 16 * 60 + 30, self::TZ, []);

        $this->assertSame(0, $empty->minutesBetween($this->at('2026-12-07 09:00'), $this->at('2026-12-09 09:00')));
        $this->assertSame($this->at('2026-12-07 09:00')->getTimestamp(), $empty->addMinutes($this->at('2026-12-07 09:00'), 60)->getTimestamp());
    }

    public function test_the_continuous_clock_counts_every_minute(): void
    {
        $clock = new ContinuousCalendar;

        $this->assertSame($this->at('2026-12-13 03:00')->getTimestamp(), $clock->addMinutes($this->at('2026-12-12 22:00'), 300)->getTimestamp());
        $this->assertSame(300, $clock->minutesBetween($this->at('2026-12-12 22:00'), $this->at('2026-12-13 03:00')));
        $this->assertSame(0, $clock->minutesBetween($this->at('2026-12-13 03:00'), $this->at('2026-12-12 22:00')));
    }

    public function test_minutes_of_an_hour_and_minute_string(): void
    {
        $this->assertSame(8 * 60 + 30, BusinessCalendar::minutesOf('08:30'));
        $this->assertSame(16 * 60, BusinessCalendar::minutesOf('16:00'));
    }
}
