<?php

declare(strict_types=1);

namespace App\Http\Controllers\Governance;

use App\Http\Controllers\Controller;
use App\Models\SupportCalendar;
use App\Services\Governance\GovernanceRefused;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;

/** What the governance controllers share: the organisation's time zone, and turning a refusal into words on the page. */
abstract class GovernanceController extends Controller
{
    protected function timezone(): string
    {
        return SupportCalendar::query()->value('timezone') ?: 'Africa/Johannesburg';
    }

    /** A date and time typed in the organisation's time zone (a datetime-local field), as the instant it is. */
    protected function instant(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $this->timezone())->utc();
        } catch (\Throwable) {
            throw new GovernanceRefused('That date and time could not be read.');
        }
    }

    /** @param  callable(): mixed  $do */
    protected function run(callable $do, string $done, ?string $to = null): RedirectResponse
    {
        try {
            $do();
        } catch (GovernanceRefused $e) {
            return back()->withInput()->withErrors(['governance' => $e->getMessage()]);
        }

        return ($to !== null ? redirect($to) : back())->with('status', $done);
    }
}
