<?php

/* Seeds one company with a large register straight into the tables (bulk inserts, not the services: this is a load shape, not a workflow). */

use App\Models\Team;
use App\Models\User;
use App\Services\Access\OrganisationBootstrap;
use App\Services\Audit\AuditLog;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

$assets = (int) getenv('PERF_ASSETS');
$audit = (int) getenv('PERF_AUDIT');

$owner = User::factory()->withPersonalTeam()->create(['name' => 'Perf Owner', 'email' => 'perf@example.test']);
$owner->forceFill(['email_verified_at' => now()])->save();
$team = Team::query()->forceCreate(['user_id' => $owner->id, 'name' => 'Perf Company', 'personal_team' => false, 'infodot_team_uuid' => '00000000-0000-4000-8000-000000000002']);
$owner->switchTeam($team);
app(OrganisationBootstrap::class)->ensureOwnerIsAdministrator($owner, $team);
$org = (int) $team->id;
$now = now()->toDateTimeString();

foreach (range(1, 20) as $i) {
    DB::table('departments')->insert(['organisation_id' => $org, 'code' => 'D'.$i, 'name' => 'Department '.$i, 'created_at' => $now, 'updated_at' => $now]);
}
foreach (range(1, 60) as $i) {
    DB::table('cost_centres')->insert(['organisation_id' => $org, 'code' => 'C'.$i, 'name' => 'Cost centre '.$i, 'department_id' => ($i % 20) + 1, 'created_at' => $now, 'updated_at' => $now]);
}
foreach (range(1, 200) as $i) {
    DB::table('locations')->insert(['organisation_id' => $org, 'code' => 'L'.$i, 'name' => 'Site '.$i, 'depth' => 0, 'created_at' => $now, 'updated_at' => $now]);
}
foreach (range(1, 30) as $i) {
    DB::table('asset_categories')->insert(['organisation_id' => $org, 'code' => 'K'.$i, 'name' => 'Category '.$i, 'created_at' => $now, 'updated_at' => $now]);
}
foreach (range(1, 500) as $i) {
    DB::table('custodians')->insert(['organisation_id' => $org, 'name' => 'Custodian '.$i, 'department_id' => ($i % 20) + 1, 'created_at' => $now, 'updated_at' => $now]);
}

$words = ['Laptop', 'Printer', 'Server', 'Switch', 'Desk', 'Chair', 'Vehicle', 'Generator', 'Router', 'Monitor'];
$statuses = ['active', 'active', 'active', 'inactive', 'missing'];
$conditions = ['new', 'good', 'good', 'fair', 'poor'];
$lifecycles = ['in_service', 'in_service', 'in_service', 'assigned', 'retired'];

DB::connection()->disableQueryLog();
DB::beginTransaction();
$batch = [];
for ($i = 1; $i <= $assets; $i++) {
    $batch[] = [
        'organisation_id' => $org, 'asset_number' => sprintf('A%07d', $i), 'barcode' => sprintf('BC%09d', $i), 'rfid_tag' => $i % 3 === 0 ? sprintf('E200%012d', $i) : null,
        'serial_number' => sprintf('SN-%08d', $i), 'description' => $words[$i % 10].' '.$i, 'category_id' => ($i % 30) + 1, 'acquisition_cost_cents' => 100000 + ($i % 997) * 1000, 'current_value_cents' => 80000 + ($i % 991) * 900,
        'depreciation_method' => 'straight_line', 'useful_life_months' => 60, 'department_id' => ($i % 20) + 1, 'cost_centre_id' => ($i % 60) + 1, 'location_id' => ($i % 200) + 1, 'custodian_id' => ($i % 500) + 1,
        'status' => $statuses[$i % 5], 'condition' => $conditions[$i % 5], 'ownership' => 'owned', 'lifecycle' => $lifecycles[$i % 5], 'pending_approval' => 0, 'created_by' => $owner->id, 'created_at' => $now, 'updated_at' => $now,
    ];

    if (count($batch) === 500) {
        DB::table('assets')->insert($batch);
        $batch = [];
    }
}
if ($batch !== []) {
    DB::table('assets')->insert($batch);
}
DB::commit();

// The other tables that grow with use: verification rounds, support calls, assessments and movements.
$bulk = function (string $table, int $count, callable $row) {
    DB::beginTransaction();
    $batch = [];
    for ($i = 1; $i <= $count; $i++) {
        $batch[] = $row($i);

        if (count($batch) === 500) {
            DB::table($table)->insert($batch);
            $batch = [];
        }
    }
    if ($batch !== []) {
        DB::table($table)->insert($batch);
    }
    DB::commit();
};

DB::table('verification_projects')->insert(['organisation_id' => $org, 'name' => 'Annual verification', 'status' => 'active', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'created_by' => $owner->id, 'created_at' => $now, 'updated_at' => $now]);
$bulk('verification_records', $assets, fn ($i) => ['organisation_id' => $org, 'project_id' => 1, 'asset_id' => $i, 'scanned_code' => sprintf('BC%09d', $i), 'outcome' => ['present', 'present', 'present', 'not_found', 'unregistered'][$i % 5], 'is_current' => 1, 'location_id' => ($i % 200) + 1, 'verified_by' => $owner->id, 'verified_at' => date('Y-m-d H:i:s', 1767225600 + $i * 30), 'received_at' => $now, 'device_id' => 'dev', 'idempotency_key' => 'k'.$i, 'created_at' => $now, 'updated_at' => $now]);
$bulk('support_calls', (int) ($assets / 3), fn ($i) => ['organisation_id' => $org, 'reference' => sprintf('SC-%06d', $i), 'kind' => 'incident', 'category' => 'hardware', 'title' => 'Printer '.$i.' jams', 'description' => 'It jams.', 'requester_id' => $owner->id, 'impact' => 2, 'urgency' => 2, 'priority' => 'medium', 'status' => ['new', 'in_progress', 'resolved', 'closed'][$i % 4], 'line' => 1, 'created_at' => date('Y-m-d H:i:s', 1767225600 + $i * 60), 'updated_at' => $now]);
$bulk('condition_assessments', (int) ($assets / 2), fn ($i) => ['organisation_id' => $org, 'asset_id' => $i, 'condition' => 'good', 'assessed_by' => $owner->id, 'assessed_on' => date('Y-m-d', 1767225600 + ($i % 300) * 86400), 'deteriorated' => 0, 'created_at' => $now, 'updated_at' => $now]);
$bulk('movements', (int) ($assets / 5), fn ($i) => ['organisation_id' => $org, 'reference' => sprintf('MV-%06d', $i), 'status' => 'completed', 'reason' => 'Relocation', 'planned_on' => date('Y-m-d', 1767225600 + ($i % 300) * 86400), 'requested_by' => $owner->id, 'to_location_id' => ($i % 200) + 1, 'created_at' => $now, 'updated_at' => $now]);
$bulk('movement_items', (int) ($assets / 5), fn ($i) => ['organisation_id' => $org, 'movement_id' => $i, 'asset_id' => $i, 'status' => 'received', 'created_at' => $now, 'updated_at' => $now]);

// The audit chain: rows are written straight into the chain with the chain's own hash (AuditLog::hashOf), so AuditLog::verify can walk them.
$prev = str_repeat('0', 64);
$seq = (int) (DB::table('audit_chains')->where('chain', $org)->value('head_seq') ?? 0);
if ($seq > 0) {
    $prev = (string) DB::table('audit_chains')->where('chain', $org)->value('head_hash');
}
DB::beginTransaction();
$batch = [];
for ($i = 1; $i <= $audit; $i++) {
    $seq++;
    $row = [
        'chain' => $org, 'seq' => $seq, 'organisation_id' => $org, 'actor_id' => $owner->id, 'action' => ['asset.updated', 'asset.created', 'movement.recorded', 'import.committed'][$i % 4],
        'subject_type' => 'asset', 'subject_id' => ($i % max(1, $assets)) + 1, 'before' => null, 'after' => '{"note":"load"}', 'reason' => null, 'source' => 'web', 'approval_status' => null,
        'request_id' => null, 'ip_hash' => null, 'created_at' => now()->utc()->format('Y-m-d H:i:s.u'), 'prev_hash' => $prev,
    ];
    $row['hash'] = AuditLog::hashOf($row);
    $prev = $row['hash'];
    $batch[] = $row;

    if (count($batch) === 500) {
        DB::table('audit_entries')->insert($batch);
        $batch = [];
    }
}
if ($batch !== []) {
    DB::table('audit_entries')->insert($batch);
}
DB::table('audit_chains')->updateOrInsert(['chain' => $org], ['head_seq' => $seq, 'head_hash' => $prev]);
DB::commit();

echo "seeded org {$org}: {$assets} assets, {$audit} audit entries\n";
