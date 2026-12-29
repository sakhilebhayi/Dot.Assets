<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Only on MariaDB; SQLite and PostgreSQL already work this way, so nothing changes there.
 *
 *  - Numbers, codes and references are compared letter for letter. MariaDB's own rule treats AB-1 and ab-1 as the same number, which would refuse a register
 *    that holds both and would hide them from the check for numbers that differ only by their capitals.
 *  - A long text may be longer than the 64 KB MariaDB gives a `text` column: the audit trail keeps what a record was before and after a change.
 *
 * It can run more than once.
 */
return new class extends Migration
{
    private const LETTER_FOR_LETTER = [
        'asset_categories' => ['code', 'asset_class'], 'locations' => ['code'], 'departments' => ['code'], 'cost_centres' => ['code'], 'custodians' => ['employee_number'],
        'assets' => ['asset_number', 'barcode', 'rfid_tag', 'serial_number', 'financial_reference', 'gl_account', 'invoice_reference'],
        'asset_sources' => ['record_uuid'], 'import_batches' => ['batch_key'], 'import_sources' => ['host_key'],
        'financial_register_lines' => ['asset_number', 'cost_centre_code', 'gl_account'], 'ledger_lines' => ['gl_account', 'asset_class'],
        'match_links' => ['finance_number_key'], 'reconciliation_runs' => ['series_key'], 'reconciliation_exceptions' => ['asset_number'],
        'reconciliation_rollforward' => ['gl_account', 'asset_class'],
        'verification_records' => ['scanned_code', 'device_id', 'idempotency_key'], 'register_documents' => ['document_key'], 'automation_runs' => ['claim', 'period_key'],
        'users' => ['infodot_user_uuid'], 'teams' => ['infodot_team_uuid'], 'dotconnect_events' => ['event_id'], 'dotsso_claims' => ['claim_id', 'user_key'],
        'webhook_deliveries' => ['event_id'], 'cache' => ['key'], 'cache_locks' => ['key'],
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $columns = DB::select('select table_name as t, column_name as c, column_type as type, is_nullable as empty_allowed, column_default as standard from information_schema.columns where table_schema = database() order by table_name, ordinal_position');

        foreach ($columns as $column) {
            if ($column->type === 'text') {
                $this->modify($column, 'mediumtext');
            } elseif (in_array($column->c, self::LETTER_FOR_LETTER[$column->t] ?? [], true)) {
                $this->modify($column, $column->type.' character set utf8mb4 collate utf8mb4_bin');
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: the columns hold what they held before.
    }

    private function modify(object $column, string $type): void
    {
        $standard = $column->standard === null || $column->standard === 'NULL' ? '' : ' default '.$column->standard;

        DB::statement("alter table `{$column->t}` modify `{$column->c}` {$type} ".($column->empty_allowed === 'YES' ? 'null' : 'not null').$standard);
    }
};
