<?php

declare(strict_types=1);

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Jobs\RunBackup;
use App\Jobs\RunRestoreTest;
use App\Models\CapacitySnapshot;
use App\Models\NotificationDelivery;
use App\Models\Outage;
use App\Models\StorageQuota;
use App\Models\SupportCalendar;
use App\Models\Team;
use App\Services\Audit\AuditLog;
use App\Services\Operations\Availability;
use App\Services\Operations\Backups;
use App\Services\Operations\Capacity;
use App\Services\Operations\Retention;
use App\Services\Operations\StorageUsage;
use App\Support\CurrentOrganisation;
use App\Support\EssentialCron;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;
use Throwable;

/** The operations area (spec sections 26, 27, 34, 35, 36, 49): status, availability, storage and retention, capacity, backups and the organisation's settings. Real records only. */
class OperationsController extends Controller
{
    public function __construct(
        private readonly Availability $availability, private readonly StorageUsage $storage, private readonly Retention $retention,
        private readonly Capacity $capacity, private readonly Backups $backups, private readonly AuditLog $audit,
    ) {}

    public function index(): View
    {
        $org = (int) CurrentOrganisation::id();
        $now = CarbonImmutable::now();
        $month = $this->availability->figure($now->startOfMonth(), $now);
        $newest = $this->safeNewest();

        return view('operations.index', [
            'current' => $this->availability->current(), 'month' => $month, 'storagePercent' => $this->storage->percent($org), 'storageLevel' => $this->storage->warningLevel($org),
            'backup' => $newest, 'restore' => $this->safeRestore(), 'cron' => $this->cronState(),
            'failures' => NotificationDelivery::query()->where('organisation_id', $org)->where('status', 'failed')->where('created_at', '>=', $now->subDays(7))->count(),
            'sent' => NotificationDelivery::query()->where('organisation_id', $org)->where('status', 'sent')->where('created_at', '>=', $now->subDays(7))->count(),
        ]);
    }

    public function availability(Request $request): View
    {
        $now = CarbonImmutable::now();

        return view('operations.availability', [
            'current' => $this->availability->current(), 'months' => array_reverse($this->availability->monthly(12)), 'quarter' => $this->availability->figure($now->subDays(90), $now),
            'outages' => Outage::query()->orderByDesc('started_at')->limit(50)->get(), 'manage' => $request->user()->can('operations-manage'), 'since' => $this->availability->hasProbes(),
        ]);
    }

    public function storeOutage(Request $request): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:planned,unplanned'], 'started_at' => ['required', 'date'], 'ended_at' => ['nullable', 'date'], 'summary' => ['required', 'string', 'max:300']]);

        try {
            $this->availability->record($request->user(), $data['kind'], $this->instant($data['started_at']), blank($data['ended_at'] ?? null) ? null : $this->instant($data['ended_at']), $data['summary']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['operations' => $e->getMessage()]);
        }

        return back()->with('status', 'The outage is recorded.');
    }

    public function closeOutage(Request $request, Outage $outage): RedirectResponse
    {
        $data = $request->validate(['ended_at' => ['required', 'date']]);

        try {
            $this->availability->close($request->user(), $outage, $this->instant($data['ended_at']));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['operations' => $e->getMessage()]);
        }

        return back()->with('status', 'The outage is closed.');
    }

    public function storage(Request $request): View
    {
        $org = (int) CurrentOrganisation::id();
        $orphans = $this->storage->orphans($org, 5000);

        return view('operations.storage', [
            'categories' => $this->storage->categories($org), 'total' => $this->storage->total($org), 'quota' => $this->storage->quota($org), 'percent' => $this->storage->percent($org),
            'level' => $this->storage->warningLevel($org), 'orphanCount' => count($orphans), 'orphanBytes' => array_sum($orphans), 'manage' => $request->user()->can('operations-manage'),
            'periods' => array_map(fn (string $key) => ['key' => $key, 'label' => Retention::CATEGORIES[$key][0], 'note' => Retention::CATEGORIES[$key][1], 'days' => $this->retention->days($org, $key)], array_keys(Retention::CATEGORIES)),
        ]);
    }

    public function saveQuota(Request $request): RedirectResponse
    {
        $data = $request->validate(['quota_gb' => ['required', 'numeric', 'min:0.1', 'max:100000']]);
        $org = (int) CurrentOrganisation::id();
        $before = $this->storage->quota($org);
        $bytes = (int) round(((float) $data['quota_gb']) * 1024 * 1024 * 1024);
        StorageQuota::query()->updateOrCreate(['organisation_id' => $org], ['quota_bytes' => $bytes]);
        $this->audit->record('storage.quota_set', ['subject_type' => 'storage', 'before' => ['quota_bytes' => $before], 'after' => ['quota_bytes' => $bytes]]);

        return back()->with('status', 'The quota is saved.');
    }

    public function saveRetention(Request $request): RedirectResponse
    {
        $data = $request->validate(['days' => ['required', 'array'], 'days.*' => ['nullable', 'integer', 'min:0', 'max:3650']]);
        $org = (int) CurrentOrganisation::id();
        $changes = [];

        foreach (array_keys(Retention::CATEGORIES) as $key) {
            $new = (int) ($data['days'][$key] ?? 0);
            $old = $this->retention->days($org, $key);

            if ($new !== $old) {
                $this->retention->set($org, $key, $new);
                $changes[$key] = ['from' => $old, 'to' => $new];
            }
        }

        if ($changes !== []) {
            $this->audit->record('retention.periods_set', ['subject_type' => 'retention', 'after' => $changes]);
        }

        return back()->with('status', $changes === [] ? 'Nothing changed.' : 'The retention periods are saved. 0 keeps everything.');
    }

    public function capacity(): View
    {
        $snapshots = CapacitySnapshot::query()->orderByDesc('taken_on')->limit(30)->get();
        $latest = $snapshots->first();

        return view('operations.capacity', [
            'snapshots' => $snapshots, 'latest' => $latest, 'wal' => $this->capacity->walHealth(), 'projection' => $this->capacity->projection(),
            'tables' => $latest === null ? [] : collect($latest->tables)->sortDesc()->take(12)->all(), 'live' => $this->capacity->databaseBytes(),
        ]);
    }

    public function backups(Request $request): View
    {
        return view('operations.backups', [
            'list' => $this->safeList(), 'restore' => $this->safeRestore(), 'cron' => $this->cronState(), 'sqlite' => DB::connection()->getDriverName() === 'sqlite',
            'manage' => $request->user()->can('backups-manage'),
        ]);
    }

    public function takeBackup(Request $request): RedirectResponse
    {
        RunBackup::dispatch();
        $this->audit->record('backup.requested', ['actor' => $request->user(), 'subject_type' => 'backup']);

        return back()->with('status', 'A backup has been queued. It appears here in a minute or two, and is restore-tested when it is taken.');
    }

    public function testBackup(Request $request): RedirectResponse
    {
        $data = $request->validate(['file' => ['nullable', 'string', 'max:80', 'regex:/^assets-\d{8}-\d{6}\.sqlite$/']]);
        RunRestoreTest::dispatch($data['file'] ?? null);
        $this->audit->record('backup.restore_test_requested', ['actor' => $request->user(), 'subject_type' => 'backup']);

        return back()->with('status', 'A restore test has been queued. Its result replaces the one below when it is done.');
    }

    public function settings(): View
    {
        return view('operations.settings', ['team' => Team::query()->findOrFail(CurrentOrganisation::id())]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate(['currency_code' => ['required', 'string', 'size:3', 'alpha'], 'currency_symbol' => ['required', 'string', 'max:4']]);
        $team = Team::query()->findOrFail(CurrentOrganisation::id());
        $before = ['code' => $team->currency_code, 'symbol' => $team->currency_symbol];
        $team->forceFill(['currency_code' => strtoupper($data['currency_code']), 'currency_symbol' => trim($data['currency_symbol'])])->save();
        CurrentOrganisation::forgetCurrency();
        $this->audit->record('organisation.currency_set', ['subject_type' => 'organisation', 'subject_id' => $team->getKey(), 'before' => $before, 'after' => ['code' => $team->currency_code, 'symbol' => $team->currency_symbol]]);

        return back()->with('status', 'The currency is saved. Amounts are stored in whole cents of it; nothing is converted.');
    }

    /** @return array{essential_only: bool, paused: list<string>, running: list<string>} */
    private function cronState(): array
    {
        // The schedule is defined in routes/console.php, which only the console kernel loads: a web request has to ask for it, or the page would list nothing.
        app(Kernel::class)->bootstrap();
        $paused = [];
        $running = [];

        foreach (app(Schedule::class)->events() as $event) {
            $label = (string) ($event->description ?: $event->command);

            if (config('dot_cron.essential_only') && ! EssentialCron::isEssential($event)) {
                $paused[] = $label;
            } else {
                $running[] = $label;
            }
        }

        return ['essential_only' => (bool) config('dot_cron.essential_only'), 'paused' => $paused, 'running' => $running];
    }

    /** @return array{file: string, bytes: int, created_at: string}|null */
    private function safeNewest(): ?array
    {
        try {
            return DB::connection()->getDriverName() === 'sqlite' ? $this->backups->newest() : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return list<array{file: string, bytes: int, created_at: string}> */
    private function safeList(): array
    {
        try {
            return $this->backups->list();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{file: string, ok: bool, checks: list<array{name: string, ok: bool, detail: string}>, at: string}|null */
    private function safeRestore(): ?array
    {
        try {
            return $this->backups->lastRestoreTest();
        } catch (Throwable) {
            return null;
        }
    }

    /** A date and time typed in the organisation's time zone, as the instant it is. */
    private function instant(string $value): CarbonImmutable
    {
        $zone = SupportCalendar::query()->value('timezone') ?: 'Africa/Johannesburg';

        return CarbonImmutable::parse($value, $zone)->utc();
    }
}
