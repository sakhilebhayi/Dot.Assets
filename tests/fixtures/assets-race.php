<?php

/*
 * Six people act at the same moment. Everybody gets an answer in plain words, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows: never for a real database.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Enums\DisposalMethod;
use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\ImportBatch;
use App\Models\Location;
use App\Models\MaintenancePlan;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Models\VerificationProject;
use App\Models\WorkOrder;
use App\Services\Access\ApprovalRefused;
use App\Services\Access\RoleAssignments;
use App\Services\Audit\AuditLog;
use App\Services\Disposal\DisposalRefused;
use App\Services\Disposal\Disposals;
use App\Services\Import\ImportRunner;
use App\Services\Maintenance\Maintenance;
use App\Services\Maintenance\MaintenanceRefused;
use App\Services\Movement\MovementRefused;
use App\Services\Movement\Movements;
use App\Services\Reconciliation\ReconciliationRefused;
use App\Services\Reconciliation\ReconciliationRuns;
use App\Services\Register\AssetChanges;
use App\Services\Register\Settings;
use App\Services\Register\StructureService;
use App\Services\Support\SupportCalls;
use App\Services\Support\SupportRefused;
use App\Services\Verification\VerificationProjects;
use App\Services\Verification\VerificationRefused;
use App\Services\Verification\VerificationSync;
use App\Support\CurrentOrganisation;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Concerns\BuildsRegister;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    // Everything a page has read before the button is pressed is read before the moment, as it would be.
    $me = isset($id['people']) ? User::findOrFail($id['people'][$n]) : null;
    $me && Auth::setUser($me);
    Bus::fake(); // what the work asks a worker to do later is not part of the moment
    $in = fn (callable $do) => isset($id['teams']) ? CurrentOrganisation::run($id['teams'][$n], $do) : $do();
    $ready = $in(function () use ($argv, $n, $id, $me): Closure {
        $asset = isset($id['asset']) ? Asset::findOrFail($id['asset']) : null;
        $order = isset($id['order']) ? WorkOrder::findOrFail($id['order']) : null;
        $batch = isset($id['batch']) ? ImportBatch::findOrFail($id['batch']) : null;
        $project = isset($id['project']) ? VerificationProject::findOrFail($id['project']) : null;
        $role = isset($id['roles']) ? RoleAssignment::findOrFail($id['roles'][$n]) : null;
        $place = isset($id['places']) ? Location::findOrFail($id['places'][$n % 2]) : null;
        $changes = app(AssetChanges::class);
        $scan = fn (): array => (function (array $r): array {
            getenv('WHY') && fwrite(STDERR, json_encode($r)."\n");

            return $r;
        })(app(VerificationSync::class)->submit($me, "device-{$n}", [['key' => Str::random(32), 'project_id' => $id['project'], 'code' => $id['code'], 'outcome' => 'present', 'verified_at' => now()->toIso8601String()]]));

        return match ($argv[1]) {
            'person' => fn () => app(ProvisionUserFromInfoDot::class)->create($id['email'], 'New Person', $id['uuid']),
            'company' => fn () => app(SyncTeamsFromInfoDot::class)($me, ['teams' => [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin']], 'current_team_uuid' => $id['uuid']]),
            'register' => fn () => $changes->create($me, ['description' => "New laptop {$n}"]),
            'edit' => fn () => $changes->update($me, $asset, [['description', 'serial_number', 'manufacturer', 'model', 'notes', 'supplier'][$n] => "by {$n} ".Str::random(8)]),
            'call' => fn () => app(SupportCalls::class)->create($me, ['kind' => 'incident', 'category' => 'software', 'title' => "Help {$n}", 'description' => 'It does not open.', 'impact' => 2, 'urgency' => 2]),
            'move' => fn () => app(Movements::class)->request($me, [$asset->id], ['location_id' => $id['to']], 'Needed there', now()->addDay()->toDateString()),
            'scrap' => fn () => app(Disposals::class)->request($me, $asset, DisposalMethod::cases()[0], 'Broken', now()->toDateString(), '100.00', 'A buyer'),
            'finish' => fn () => $n % 2 ? app(Maintenance::class)->complete($me, $order, 100 * $n, null) : app(Maintenance::class)->cancel($me, $order, 'Not needed'),
            'due' => fn () => app(Maintenance::class)->generateDue(),
            'import' => fn () => app(ImportRunner::class)->decide($me, $batch, $n % 2 === 0, 'As seen'),
            'admins' => fn () => app(RoleAssignments::class)->revoke($me, $role, 'console'),
            'grant' => fn () => app(RoleAssignments::class)->assign($me, User::findOrFail($id['person']), Role::Auditor, source: 'console'),
            'count' => fn () => array_map(fn (array $r) => $r['result'] ?? $r['status'] ?? null, $scan()),
            'stop' => fn () => $n === 0 ? app(VerificationProjects::class)->close($me, $project) : $scan(),
            'run' => fn () => app(ReconciliationRuns::class)->start($me, []),
            'nest' => fn () => app(StructureService::class)->update($me, $place, ['parent_id' => $id['places'][1 - $n % 2]]),
            'settings' => fn () => app(Settings::class)->current(),
        };
    });
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    try {
        $in($ready);
        echo 'fine';
    } catch (ValidationException|ApprovalRefused|DisposalRefused|MaintenanceRefused|MovementRefused|ReconciliationRefused|SupportRefused|VerificationRefused|ModelNotFoundException $e) {
        getenv('WHY') && fwrite(STDERR, $argv[1].': '.$e->getMessage()."\n");
        echo 'refused';
    }
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.3);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());
    getenv('WHY') && fwrite(STDERR, $all[1]->getErrorOutput());
    $said = array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() && in_array($p->getOutput(), ['fine', 'refused'], true) ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
    ksort($said);

    return $said;
}

$bad = 0;
/** @param int|null $fine how many should have been told yes; null when either answer is right */
$say = function (string $what, int $round, bool $ok, array $said, string $found, ?int $fine) use (&$bad): void {
    $ok = $ok && array_diff_key($said, ['fine' => 1, 'refused' => 1]) === [] && ($fine === null || ($said['fine'] ?? 0) === $fine);
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$make = new class
{
    use BuildsRegister {
        company as public;
        member as public;
        structure as public;
        approvedAsset as public;
    }
};
$companies = [];

for ($round = 1; $round <= (int) (getenv('ROUNDS') ?: 3); $round++) {
    [$team, $owner] = $make->company("Race company {$round}");
    $companies[] = $team->id;
    $people = array_map(fn () => $make->member($team, Role::AssetManager), range(0, 5));
    $ids = array_map(fn (User $u) => $u->id, $people);
    $here = ['teams' => array_fill(0, 6, $team->id), 'people' => $ids];
    $in = fn (callable $do) => CurrentOrganisation::run($team->id, $do);
    $where = $make->structure($team);
    $asset = function () use ($make, $team, $people, $where): Asset {
        static $n = 0;

        return $make->approvedAsset($team, $people[0], $people[1], ['description' => 'Race asset', 'barcode' => 'RACE-'.$team->id.'-'.++$n, 'lifecycle' => 'in_service', 'department_id' => $where['department']->id,
            'cost_centre_id' => $where['cost_centre']->id, 'location_id' => $where['location']->id, 'custodian_id' => $where['custodian']->id, 'category_id' => $where['category']->id]);
    };
    $rows = fn (string $table) => DB::table($table)->where('organisation_id', $team->id);

    $said = six('person', ['uuid' => (string) Str::uuid(), 'email' => $email = 'race-'.Str::uuid().'@example.test']);
    $found = DB::table('users')->where('email', $email)->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account", 6);

    $said = six('company', ['people' => array_map(fn () => User::factory()->withPersonalTeam()->create()->id, range(0, 5)), 'uuid' => $new = (string) Str::uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + DB::table('team_user')->where('team_id', $made[0]->id)->count() : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people", 6);

    $said = six('settings', $here);
    $found = $rows('register_settings')->count();
    $say('the first look at the settings, six times', $round, $found === 1, $said, "{$found} row", 6);

    $said = six('register', $here);
    $numbers = $rows('assets')->pluck('asset_number');
    $say('six assets registered', $round, $numbers->count() === 6 && $numbers->unique()->count() === 6, $said, $numbers->unique()->count().' numbers for '.$numbers->count().' assets', 6);

    $others = array_map(function () use ($make): array {
        [$t] = $make->company('Another company');

        return [$t->id, $make->member($t, Role::AssetManager)->id];
    }, range(0, 5));
    array_push($companies, ...array_column($others, 0));
    $said = six('register', ['teams' => array_column($others, 0), 'people' => array_column($others, 1)]);
    $found = DB::table('assets')->whereIn('organisation_id', array_column($others, 0))->where('asset_number', 'A-000001')->count();
    $say('six businesses register their first asset', $round, $found === 6, $said, "{$found} first numbers", 6);

    $a = $asset();
    $said = six('edit', $here + ['asset' => $a->id]);
    $now = (array) $rows('assets')->where('id', $a->id)->first();
    $kept = count(array_filter($now, fn ($v) => is_string($v) && str_starts_with($v, 'by ')));
    $say('six people change one asset', $round, $kept === 6, $said, "{$kept} changes kept", 6);

    $said = six('call', $here);
    $found = $rows('support_calls')->pluck('reference')->unique()->count();
    $say('six calls for help', $round, $found === 6, $said, "{$found} numbers", 6);

    $to = $in(fn () => Location::create(['code' => 'DEP', 'name' => 'Depot', 'depth' => 0]));
    $said = six('move', $here + ['asset' => $a->id, 'to' => $to->id]);
    $found = $rows('movements')->count();
    $say('one asset asked for by six people', $round, $found === 1, $said, "{$found} movement", 1);

    $b = $asset();
    $said = six('scrap', $here + ['asset' => $b->id]);
    $found = $rows('disposals')->count();
    $say('one asset scrapped six times', $round, $found === 1, $said, "{$found} request", 1);

    $order = $in(fn () => app(Maintenance::class)->raise($people[0], ['asset_id' => $a->id, 'title' => 'Service', 'due_on' => now()->toDateString()]));
    $said = six('finish', $here + ['order' => $order->id]);
    $told = $rows('audit_entries')->where('subject_type', 'work_order')->where('subject_id', $order->id)->whereIn('action', ['maintenance.work_order_completed', 'maintenance.work_order_cancelled'])->count();
    $say('one job finished and cancelled', $round, $told === 1, $said, "{$told} answer", 1);

    $plan = $in(fn () => MaintenancePlan::forceCreate(['name' => 'Service', 'asset_id' => $b->id, 'interval_days' => 30, 'next_due_on' => now()->toDateString(), 'active' => true, 'created_by' => $people[0]->id]));
    $said = six('due', $here);
    $found = $rows('work_orders')->where('maintenance_plan_id', $plan->id)->count();
    $say('the schedule runs six times', $round, $found === 1, $said, "{$found} job", 6);

    $batch = $in(fn () => ImportBatch::forceCreate(['kind' => 'asset_register', 'status' => ImportStatus::AwaitingApproval, 'original_name' => 'a.csv', 'stored_path' => 'imports/none.csv', 'format' => 'csv', 'size_bytes' => 1, 'file_hash' => str_repeat('a', 64), 'batch_key' => Str::random(20), 'uploaded_by' => $owner->id]));
    $said = six('import', $here + ['batch' => $batch->id]);
    $told = $rows('audit_entries')->where('subject_type', 'import_batch')->where('subject_id', $batch->id)->whereIn('action', ['import.approved', 'import.rejected'])->count();
    $say('one import approved and turned down', $round, $told === 1, $said, "{$told} decision", 1);

    $admins = array_map(fn () => $make->member($team, Role::SystemAdministrator), range(0, 5));
    $roles = $in(fn () => array_map(fn (User $u) => RoleAssignment::where('user_id', $u->id)->value('id'), $admins));
    $said = six('admins', $here + ['roles' => $roles]);
    $left = $rows('role_assignments')->where('role', Role::SystemAdministrator->value)->count();
    $say('six administrators taken away', $round, $left === 1, $said, "{$left} left", 5);

    $said = six('grant', $here + ['person' => $owner->id]);
    $found = $rows('role_assignments')->where('user_id', $owner->id)->where('role', Role::Auditor->value)->count();
    $say('one role given six times', $round, $found === 1, $said, "{$found} role", 1);

    $officers = array_map(fn () => $make->member($team, Role::VerificationOfficer), range(0, 5));
    $officer = array_map(fn (User $u) => $u->id, $officers);
    $project = $in(function () use ($people, $officer) {
        $all = app(VerificationProjects::class);
        $p = $all->create($people[0], ['name' => 'Count', 'period_start' => now()->toDateString(), 'period_end' => now()->addDay()->toDateString()]);
        $all->setVerifiers($people[0], $p, $officer);

        return $all->activate($people[0], $p);
    });
    $said = six('count', ['people' => $officer] + $here + ['project' => $project->id, 'code' => $a->barcode]);
    $current = $rows('verification_records')->where('asset_id', $a->id)->where('is_current', true)->count();
    $found = $rows('verification_records')->where('asset_id', $a->id)->count();
    $say('six people scan one asset', $round, $found === 6 && $current === 1, $said, "{$found} scans, {$current} counts", 6);

    $said = six('stop', ['people' => [$people[0]->id, ...array_slice($officer, 1)]] + $here + ['project' => $project->id, 'code' => $b->barcode]);
    $scanned = $rows('verification_records')->where('asset_id', $b->id)->exists();
    $missed = $rows('verification_discrepancies')->where('asset_id', $b->id)->where('type', 'not_scanned')->exists();
    $say('a count closed while people scan', $round, $scanned !== $missed, $said, $scanned && $missed ? 'scanned and reported missing' : 'one story', 6);

    $in(fn () => ImportBatch::forceCreate(['kind' => 'financial_register', 'status' => ImportStatus::Applied, 'applied_at' => now(), 'options' => ['as_at' => '2026-03-31'], 'original_name' => 'f.csv', 'stored_path' => 'imports/none.csv', 'format' => 'csv', 'size_bytes' => 1, 'file_hash' => str_repeat('b', 64), 'batch_key' => Str::random(20), 'uploaded_by' => $owner->id]));
    $said = six('run', $here);
    $found = $rows('reconciliation_runs')->count();
    $say('one reconciliation started six times', $round, $found === 1, $said, "{$found} run", 6);

    $pair = $in(fn () => [Location::create(['code' => 'N', 'name' => 'North', 'depth' => 0])->id, Location::create(['code' => 'S', 'name' => 'South', 'depth' => 0])->id]);
    $said = six('nest', $here + ['places' => $pair]);
    $found = $rows('locations')->whereIn('id', $pair)->whereNotNull('parent_id')->count();
    $say('two places put inside each other', $round, $found === 1, $said, "{$found} inside the other", null);
}

$broken = array_filter($companies, fn (int $id) => ! app(AuditLog::class)->verify($id)['ok']);
$bad += count($broken);
echo $broken === [] ? 'ok   ' : 'FAIL ', count($companies) - count($broken), ' of ', count($companies), " audit trails are unbroken\n";
echo $bad === 0 ? "EVERY RACE CAME OUT RIGHT\n" : "{$bad} RACES WENT WRONG\n";
exit($bad === 0 ? 0 : 1);
