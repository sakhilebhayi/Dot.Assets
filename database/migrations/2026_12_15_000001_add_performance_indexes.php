<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P12: indexes the load check (tests/Support/perf.sh) showed to be missing. The audit report and its export sort by when an entry was written;
 * without an index on (organisation_id, created_at) every chunk of the export sorted the whole chain again (9 seconds for 50,000 rows out of 200,000).
 * Adding an index to an append-only table is allowed: the triggers refuse UPDATE and DELETE of rows, not a new access path.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->index(['organisation_id', 'created_at'], 'audit_entries_org_created_idx');
        });

        // The verification report and its export sort a company's records by when they were verified (6 seconds for 50,000 rows out of 100,000 without this).
        Schema::table('verification_records', function (Blueprint $table) {
            $table->index(['organisation_id', 'verified_at'], 'verification_records_org_verified_idx');
        });

        Schema::table('verification_discrepancies', function (Blueprint $table) {
            $table->index(['organisation_id', 'created_at'], 'verification_discrepancies_org_created_idx');
        });

        Schema::table('timesheet_entries', function (Blueprint $table) {
            $table->index(['organisation_id', 'work_date'], 'timesheet_entries_org_day_idx');
        });
    }

    public function down(): void
    {
        // MariaDB keeps one index for a reference to the company; these took its place, so it gets a plain one back first.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (['audit_entries', 'verification_records', 'verification_discrepancies', 'timesheet_entries'] as $name) {
                Schema::table($name, fn (Blueprint $table) => $table->index('organisation_id', $name.'_org_only_idx'));
            }
        }

        Schema::table('audit_entries', function (Blueprint $table) {
            $table->dropIndex('audit_entries_org_created_idx');
        });

        Schema::table('verification_records', function (Blueprint $table) {
            $table->dropIndex('verification_records_org_verified_idx');
        });

        Schema::table('verification_discrepancies', function (Blueprint $table) {
            $table->dropIndex('verification_discrepancies_org_created_idx');
        });

        Schema::table('timesheet_entries', function (Blueprint $table) {
            $table->dropIndex('timesheet_entries_org_day_idx');
        });
    }
};
