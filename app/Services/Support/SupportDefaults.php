<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Enums\SupportPriority;
use App\Models\SlaPolicy;
use App\Models\SlaTarget;
use App\Models\SupportCalendar;
use App\Models\SupportHoliday;
use App\Support\CurrentOrganisation;
use Illuminate\Support\Facades\DB;

/**
 * What a new organisation starts with, made the first time the support area needs it: the support hours of spec section 20 (08:30 to 16:30, Monday to Friday),
 * the South African public holidays of 2026 and 2027 and the two service levels (Standard and Executive). Every number is then data the administrator edits;
 * nothing here is read again once the rows exist. The holidays are seeded as NOT confirmed: the dates follow the Public Holidays Act (a holiday on a Sunday is
 * observed on the Monday) but someone must check them, and the settings page says so until they do.
 */
class SupportDefaults
{
    /** @var array<int, array{string, string}> */
    public const HOLIDAYS = [
        ['2026-01-01', "New Year's Day"], ['2026-03-21', 'Human Rights Day'], ['2026-04-03', 'Good Friday'], ['2026-04-06', 'Family Day'], ['2026-04-27', 'Freedom Day'],
        ['2026-05-01', "Workers' Day"], ['2026-06-16', 'Youth Day'], ['2026-08-10', "Public holiday (Women's Day falls on a Sunday)"], ['2026-09-24', 'Heritage Day'],
        ['2026-12-16', 'Day of Reconciliation'], ['2026-12-25', 'Christmas Day'], ['2026-12-26', 'Day of Goodwill'],
        ['2027-01-01', "New Year's Day"], ['2027-03-22', 'Public holiday (Human Rights Day falls on a Sunday)'], ['2027-03-26', 'Good Friday'], ['2027-03-29', 'Family Day'],
        ['2027-04-27', 'Freedom Day'], ['2027-05-01', "Workers' Day"], ['2027-06-16', 'Youth Day'], ['2027-08-09', "Women's Day"], ['2027-09-24', 'Heritage Day'],
        ['2027-12-16', 'Day of Reconciliation'], ['2027-12-25', 'Christmas Day'], ['2027-12-27', 'Public holiday (Day of Goodwill falls on a Sunday)'],
    ];

    /** Response and resolution targets in working minutes, by priority: critical, high, medium, low. Spec section 20: Standard 1 to 4 h and 2 to 12 h; Executive 1 to 2 h and 2 to 4 h. */
    private const STANDARD = ['critical' => [60, 120], 'high' => [120, 240], 'medium' => [180, 480], 'low' => [240, 720]];

    private const EXECUTIVE = ['critical' => [60, 120], 'high' => [60, 120], 'medium' => [90, 180], 'low' => [120, 240]];

    /** Make what is missing (the calendar, the holidays, the two service levels). Two cheap existence checks when everything is there. */
    public function ensure(): void
    {
        if (CurrentOrganisation::id() === null || (SupportCalendar::query()->exists() && SlaPolicy::query()->exists())) {
            return;
        }

        DB::transaction(function (): void {
            if (! SupportCalendar::query()->exists()) {
                SupportCalendar::query()->create([]);
            }

            if (! SupportHoliday::query()->exists()) {
                foreach (self::HOLIDAYS as [$date, $name]) {
                    SupportHoliday::query()->create(['on_date' => $date, 'name' => $name, 'confirmed' => false]);
                }
            }

            if (! SlaPolicy::query()->exists()) {
                $this->policy('Standard service', true, false, 90, self::STANDARD);
                $this->policy('Executive service', false, true, 98, self::EXECUTIVE);
            }
        });
    }

    /** @param array<string, array{int, int}> $targets */
    private function policy(string $name, bool $default, bool $executives, int $achievement, array $targets): void
    {
        $policy = SlaPolicy::query()->create(['name' => $name, 'is_default' => $default, 'for_executives' => $executives, 'continuous' => false, 'achievement_percent' => $achievement, 'warning_percent' => 80]);

        foreach (SupportPriority::cases() as $priority) {
            [$response, $resolution] = $targets[$priority->value];
            SlaTarget::query()->create(['sla_policy_id' => $policy->id, 'priority' => $priority, 'response_minutes' => $response, 'resolution_minutes' => $resolution]);
        }
    }

    /** @var array<int, BusinessCalendar> */
    private array $memo = [];

    /** Forget the calendars built so far (the settings changed). */
    public function forget(): void
    {
        $this->memo = [];
    }

    public function calendar(?bool $continuous = false): ServiceCalendar
    {
        if ($continuous) {
            return new ContinuousCalendar;
        }

        $organisation = (int) CurrentOrganisation::id();

        return $this->memo[$organisation] ??= $this->build();
    }

    private function build(): BusinessCalendar
    {
        $this->ensure();
        $calendar = SupportCalendar::query()->first() ?? new SupportCalendar(['working_days' => '1,2,3,4,5', 'opens' => '08:30', 'closes' => '16:30', 'timezone' => 'Africa/Johannesburg']);

        return new BusinessCalendar(
            $calendar->days(), BusinessCalendar::minutesOf($calendar->opens), BusinessCalendar::minutesOf($calendar->closes), $calendar->timezone,
            SupportHoliday::query()->pluck('on_date')->map(fn ($d) => $d->format('Y-m-d'))->all(),
        );
    }
}
