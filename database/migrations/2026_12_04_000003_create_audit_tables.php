<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P1: the audit trail. One chain per organisation (chain 0 for events that belong to no organisation). Each row carries the hash of the one before it and
 * its own, so removing or changing a row breaks every row after it (AuditLog::verify). The database refuses UPDATE and DELETE on audit_entries and
 * asset_changes with triggers, on every database it runs on, so a bug or a stray query cannot rewrite history either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_chains', function (Blueprint $table) {
            $table->unsignedBigInteger('chain')->primary();
            $table->unsignedBigInteger('head_seq')->default(0);
            $table->char('head_hash', 64)->default(str_repeat('0', 64));
        });

        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('chain');
            $table->unsignedBigInteger('seq');
            $table->unsignedBigInteger('organisation_id')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 64);
            $table->string('subject_type', 48)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->text('before')->nullable();
            $table->text('after')->nullable();
            $table->string('reason', 500)->nullable();
            $table->string('source', 24);
            $table->string('approval_status', 16)->nullable();
            $table->string('request_id', 40)->nullable();
            $table->char('ip_hash', 16)->nullable();
            $table->string('created_at', 32);
            $table->char('prev_hash', 64);
            $table->char('hash', 64);
            $table->unique(['chain', 'seq']);
            $table->index(['organisation_id', 'id']);
            $table->index(['organisation_id', 'subject_type', 'subject_id']);
            $table->index(['organisation_id', 'actor_id']);
            $table->index(['organisation_id', 'action']);
        });

        foreach (['audit_entries', 'asset_changes'] as $table) {
            $this->forbidChanges($table);
        }
    }

    public function down(): void
    {
        foreach (['audit_entries', 'asset_changes'] as $table) {
            $this->allowChanges($table);
        }

        Schema::dropIfExists('audit_entries');
        Schema::dropIfExists('audit_chains');
    }

    private function forbidChanges(string $table): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE OR REPLACE FUNCTION {$table}_append_only() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION '{$table} is append-only'; END; \$\$ LANGUAGE plpgsql");
            DB::unprepared("CREATE TRIGGER {$table}_no_change BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$table}_append_only()");

            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (['UPDATE' => 'update', 'DELETE' => 'delete'] as $event => $name) {
                DB::unprepared("CREATE TRIGGER {$table}_no_{$name} BEFORE {$event} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$table} is append-only'");
            }

            return;
        }

        DB::unprepared("CREATE TRIGGER {$table}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} is append-only'); END");
        DB::unprepared("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} is append-only'); END");
    }

    private function allowChanges(string $table): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_change ON {$table}");
            DB::unprepared("DROP FUNCTION IF EXISTS {$table}_append_only()");

            return;
        }

        DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_update");
        DB::unprepared("DROP TRIGGER IF EXISTS {$table}_no_delete");
    }
};
