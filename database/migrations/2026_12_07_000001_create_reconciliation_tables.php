<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P4: reconciliation. The ledger (general ledger and annual statements) arrives through the import engine into `ledger_lines`. A run compares the register
 * with the financial register, the ledger and the verification results; every difference is one exception, a trackable case with an owner, a due date and a
 * decision. A run is never edited once it is signed off: the exceptions of a signed-off run cannot be changed or removed (a trigger),
 * and a re-run is a new version. Money is integer cents; differences can be negative.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 'annual_financial_statement' is longer than the 24 characters the kind columns were made with (SQLite never checks; PostgreSQL does).
        Schema::table('import_batches', fn (Blueprint $table) => $table->string('kind', 40)->change());
        Schema::table('import_mapping_templates', fn (Blueprint $table) => $table->string('kind', 40)->change());

        Schema::create('ledger_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('batch_id')->constrained('import_batches')->restrictOnDelete();
            $table->string('source', 32);
            $table->date('period_end');
            $table->date('period_start')->nullable();
            $table->string('gl_account', 40);
            $table->string('asset_class', 120);
            $table->bigInteger('opening_cents')->default(0);
            $table->bigInteger('additions_cents')->default(0);
            $table->bigInteger('disposals_cents')->default(0);
            $table->bigInteger('depreciation_cents')->default(0);
            $table->bigInteger('closing_cents')->default(0);
            $table->index(['organisation_id', 'batch_id']);
            $table->index(['organisation_id', 'source', 'period_end']);
            $table->unique(['batch_id', 'gl_account', 'asset_class']);
        });

        // One row per organisation: the rules a run follows. Missing = the defaults in ReconciliationRules.
        Schema::create('reconciliation_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete()->unique();
            $table->unsignedBigInteger('cost_tolerance_cents')->default(100);
            $table->unsignedSmallInteger('cost_tolerance_bp')->default(0);
            $table->unsignedBigInteger('value_tolerance_cents')->default(100);
            $table->unsignedSmallInteger('value_tolerance_bp')->default(0);
            $table->unsignedSmallInteger('date_tolerance_days')->default(31);
            $table->unsignedBigInteger('rollforward_tolerance_cents')->default(100);
            $table->boolean('match_asset_number')->default(true);
            $table->boolean('match_financial_reference')->default(true);
            $table->boolean('match_barcode')->default(true);
            $table->boolean('match_rfid')->default(true);
            $table->boolean('match_serial')->default(true);
            $table->boolean('match_fuzzy')->default(true);
            $table->unsignedTinyInteger('possible_threshold')->default(70);
            $table->unsignedTinyInteger('high_threshold')->default(90);
            // Above this a fuzzy match is accepted without a person. 0 = never: a guess is never merged by itself (the default).
            $table->unsignedTinyInteger('auto_link_threshold')->default(0);
            $table->unsignedSmallInteger('due_days')->default(30);
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // A person's confirmed answer to "these two are the same asset": a finance number that is not the register's number.
        Schema::create('match_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('finance_number_key', 80);
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('exception_id')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'finance_number_key']);
            $table->index('asset_id');
        });

        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            // Runs over the same period and scope are versions of one series; a re-run is the next version.
            $table->string('series_key', 64);
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('status', 16)->default('queued');
            $table->string('phase', 40)->nullable();
            $table->unsignedInteger('progress_done')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('financial_batch_id')->constrained('import_batches')->restrictOnDelete();
            $table->foreignId('ledger_batch_id')->nullable()->constrained('import_batches')->restrictOnDelete();
            $table->foreignId('statement_batch_id')->nullable()->constrained('import_batches')->restrictOnDelete();
            $table->foreignId('verification_project_id')->nullable()->constrained('verification_projects')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('cost_centres')->restrictOnDelete();
            $table->string('inputs_hash', 64);
            $table->json('rules');
            $table->json('summary')->nullable();
            $table->string('message', 500)->nullable();
            $table->foreignId('started_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('approval_note', 500)->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'series_key', 'version']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'inputs_hash']);
        });

        Schema::create('reconciliation_counters', function (Blueprint $table) {
            $table->foreignId('organisation_id')->primary()->constrained('teams')->restrictOnDelete();
            $table->unsignedBigInteger('last_number')->default(0);
        });

        Schema::create('reconciliation_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('run_id')->constrained('reconciliation_runs')->restrictOnDelete();
            $table->unsignedBigInteger('number');
            $table->string('class', 40);
            $table->string('status', 16)->default('open');
            $table->foreignId('asset_id')->nullable()->constrained('assets')->restrictOnDelete();
            $table->unsignedBigInteger('financial_line_id')->nullable();
            $table->string('asset_number', 80);
            $table->string('match_layer', 24)->nullable();
            $table->unsignedTinyInteger('confidence')->nullable();
            $table->bigInteger('register_cents')->nullable();
            $table->bigInteger('finance_cents')->nullable();
            $table->bigInteger('difference_cents')->nullable();
            $table->json('detail')->nullable();
            $table->boolean('is_addition')->default(false);
            $table->foreignId('owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('due_on')->nullable();
            $table->string('resolution', 24)->nullable();
            $table->json('proposal')->nullable();
            $table->string('proposal_reason', 500)->nullable();
            $table->foreignId('proposed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('proposed_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->boolean('register_changed')->default(false);
            $table->timestamps();
            $table->unique(['organisation_id', 'number']);
            $table->index(['organisation_id', 'run_id', 'class']);
            $table->index(['organisation_id', 'run_id', 'status']);
            $table->index(['organisation_id', 'run_id', 'owner_id']);
            $table->index(['organisation_id', 'asset_number']);
            $table->index('asset_id');
        });

        Schema::create('reconciliation_rollforward', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('run_id')->constrained('reconciliation_runs')->restrictOnDelete();
            $table->string('source', 32);
            $table->string('gl_account', 40);
            $table->string('asset_class', 120);
            $table->bigInteger('opening_cents');
            $table->bigInteger('additions_cents');
            $table->bigInteger('disposals_cents');
            $table->bigInteger('depreciation_cents');
            $table->bigInteger('closing_cents');
            $table->bigInteger('expected_closing_cents');
            $table->bigInteger('variance_cents');
            $table->bigInteger('continuity_cents')->nullable();
            $table->bigInteger('finance_register_cents')->nullable();
            $table->bigInteger('register_cents')->nullable();
            $table->index(['run_id', 'source']);
        });

        $this->guardSignedOffRuns();
    }

    public function down(): void
    {
        $this->dropGuard();
        Schema::dropIfExists('reconciliation_rollforward');
        Schema::dropIfExists('reconciliation_exceptions');
        Schema::dropIfExists('reconciliation_counters');
        Schema::dropIfExists('reconciliation_runs');
        Schema::dropIfExists('match_links');
        Schema::dropIfExists('reconciliation_rules');
        Schema::dropIfExists('ledger_lines');
    }

    /**
     * A signed-off run is a record someone answered for. Its exceptions and roll-forward rows cannot be updated or deleted, whoever tries (a bug, a stray
     * query, someone with database access): the database refuses. Exceptions of runs that are not signed off change freely, through ExceptionWorkflow.
     */
    private function guardSignedOffRuns(): void
    {
        foreach (['reconciliation_exceptions', 'reconciliation_rollforward'] as $table) {
            if (DB::getDriverName() === 'pgsql') {
                DB::unprepared("CREATE OR REPLACE FUNCTION {$table}_signed_off() RETURNS trigger AS \$\$ BEGIN IF EXISTS (SELECT 1 FROM reconciliation_runs WHERE id = OLD.run_id AND status = 'approved') THEN RAISE EXCEPTION '{$table} of a signed-off run cannot change'; END IF; IF TG_OP = 'DELETE' THEN RETURN OLD; END IF; RETURN NEW; END; \$\$ LANGUAGE plpgsql");
                DB::unprepared("CREATE TRIGGER {$table}_signed_off BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$table}_signed_off()");

                continue;
            }

            foreach (['UPDATE' => 'update', 'DELETE' => 'delete'] as $event => $name) {
                if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                    DB::unprepared("CREATE TRIGGER {$table}_signed_off_{$name} BEFORE {$event} ON {$table} FOR EACH ROW IF EXISTS (SELECT 1 FROM reconciliation_runs WHERE id = OLD.run_id AND status = 'approved') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} of a signed-off run cannot change'; END IF");

                    continue;
                }

                DB::unprepared("CREATE TRIGGER {$table}_signed_off_{$name} BEFORE {$event} ON {$table} WHEN EXISTS (SELECT 1 FROM reconciliation_runs WHERE id = OLD.run_id AND status = 'approved') BEGIN SELECT RAISE(ABORT, '{$table} of a signed-off run cannot change'); END");
            }
        }
    }

    private function dropGuard(): void
    {
        foreach (['reconciliation_exceptions', 'reconciliation_rollforward'] as $table) {
            if (DB::getDriverName() === 'pgsql') {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_signed_off ON {$table}");
                DB::unprepared("DROP FUNCTION IF EXISTS {$table}_signed_off()");

                continue;
            }

            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_signed_off_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_signed_off_delete");
        }
    }
};
