<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Enums\SupportPriority;
use App\Http\Controllers\Controller;
use App\Models\SlaPolicy;
use App\Models\SlaTarget;
use App\Models\SupportCalendar;
use App\Models\SupportCall;
use App\Models\SupportHoliday;
use App\Services\Audit\AuditLog;
use App\Services\Support\SupportDefaults;
use App\Support\BusinessTurn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Support hours, the holidays and the service levels (spec section 20): data an administrator keeps, never fixed in code. A change applies to calls logged after it;
 * the instants already stored on open calls are not rewritten behind anyone's back (a priority change recounts one call).
 */
class SettingsController extends Controller
{
    public function __construct(private readonly SupportDefaults $defaults, private readonly AuditLog $audit) {}

    public function edit(): View
    {
        Gate::authorize('configure', SupportCall::class);
        $this->defaults->ensure();

        return view('support.settings', [
            'calendar' => SupportCalendar::query()->firstOrFail(), 'holidays' => SupportHoliday::query()->orderBy('on_date')->get(),
            'policies' => SlaPolicy::query()->with('targets')->orderBy('id')->get(), 'priorities' => SupportPriority::cases(),
            'unconfirmed' => SupportHoliday::query()->where('confirmed', false)->count(),
            'days' => [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'],
        ]);
    }

    public function hours(Request $request): RedirectResponse
    {
        Gate::authorize('configure', SupportCall::class);
        $data = $request->validate([
            'days' => ['required', 'array', 'min:1'], 'days.*' => ['integer', 'between:1,7'], 'opens' => ['required', 'date_format:H:i'], 'closes' => ['required', 'date_format:H:i', 'after:opens'],
            'timezone' => ['required', 'timezone:all'],
        ]);

        $this->defaults->ensure();
        $calendar = SupportCalendar::query()->firstOrFail();
        $before = ['days' => $calendar->working_days, 'opens' => $calendar->opens, 'closes' => $calendar->closes, 'timezone' => $calendar->timezone];
        $calendar->forceFill(['working_days' => implode(',', collect($data['days'])->map(fn ($d) => (int) $d)->unique()->sort()->values()->all()), 'opens' => $data['opens'], 'closes' => $data['closes'], 'timezone' => $data['timezone']])->save();
        $this->defaults->forget();
        $this->audit->record('support.settings.hours', ['subject' => $calendar, 'before' => $before, 'after' => ['days' => $calendar->working_days, 'opens' => $calendar->opens, 'closes' => $calendar->closes, 'timezone' => $calendar->timezone]]);

        return back()->with('status', 'Support hours saved. They apply to calls logged from now on.');
    }

    public function addHoliday(Request $request): RedirectResponse
    {
        Gate::authorize('configure', SupportCall::class);
        $data = $request->validate(['on_date' => ['required', 'date_format:Y-m-d'], 'name' => ['required', 'string', 'max:100']]);

        $holiday = SupportHoliday::query()->updateOrCreate(['on_date' => $data['on_date']], ['name' => $data['name'], 'confirmed' => true]);
        $this->defaults->forget();
        $this->audit->record('support.holiday.saved', ['subject' => $holiday, 'after' => ['on_date' => $data['on_date'], 'name' => $data['name']]]);

        return back()->with('status', 'Holiday saved.');
    }

    public function confirmHoliday(SupportHoliday $holiday): RedirectResponse
    {
        Gate::authorize('configure', SupportCall::class);
        $holiday->forceFill(['confirmed' => true])->save();
        $this->audit->record('support.holiday.confirmed', ['subject' => $holiday, 'after' => ['on_date' => $holiday->on_date->toDateString()]]);

        return back()->with('status', 'Marked as checked.');
    }

    public function removeHoliday(SupportHoliday $holiday): RedirectResponse
    {
        Gate::authorize('configure', SupportCall::class);
        $this->audit->record('support.holiday.removed', ['subject' => $holiday, 'before' => ['on_date' => $holiday->on_date->toDateString(), 'name' => $holiday->name]]);
        $holiday->delete();
        $this->defaults->forget();

        return back()->with('status', 'Holiday removed.');
    }

    public function policy(Request $request, SlaPolicy $policy): RedirectResponse
    {
        Gate::authorize('configure', SupportCall::class);

        $rules = ['achievement_percent' => ['required', 'integer', 'between:1,100'], 'warning_percent' => ['required', 'integer', 'between:1,99'], 'continuous' => ['nullable', 'boolean']];

        foreach (SupportPriority::cases() as $p) {
            $rules["response.{$p->value}"] = ['required', 'integer', 'between:1,10080'];
            $rules["resolution.{$p->value}"] = ['required', 'integer', 'between:1,43200'];
        }

        $data = $request->validate($rules);

        foreach (SupportPriority::cases() as $p) {
            if ((int) $data['resolution'][$p->value] < (int) $data['response'][$p->value]) {
                return back()->withInput()->withErrors(["resolution.{$p->value}" => 'The time to fix cannot be shorter than the time to respond.']);
            }
        }

        BusinessTurn::fresh($policy, function () use ($policy, $data): void {
            $before = $policy->load('targets')->targets->mapWithKeys(fn (SlaTarget $t) => [$t->priority->value => [$t->response_minutes, $t->resolution_minutes]])->all();
            $policy->forceFill(['achievement_percent' => (int) $data['achievement_percent'], 'warning_percent' => (int) $data['warning_percent'], 'continuous' => (bool) ($data['continuous'] ?? false)])->save();

            foreach (SupportPriority::cases() as $p) {
                SlaTarget::query()->updateOrCreate(['sla_policy_id' => $policy->getKey(), 'priority' => $p->value], ['response_minutes' => (int) $data['response'][$p->value], 'resolution_minutes' => (int) $data['resolution'][$p->value]]);
            }

            $this->audit->record('support.settings.policy', ['subject' => $policy, 'before' => $before, 'after' => ['name' => $policy->name, 'achievement' => (int) $data['achievement_percent'], 'warning' => (int) $data['warning_percent'], 'continuous' => (bool) ($data['continuous'] ?? false), 'targets' => collect($data['response'])->map(fn ($r, $k) => [(int) $r, (int) $data['resolution'][$k]])->all()]]);
        });

        return back()->with('status', "{$policy->name} saved. It applies to calls logged from now on.");
    }
}
