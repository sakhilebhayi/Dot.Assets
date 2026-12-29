<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P7: governance. Change requests with their approvers and conflicts, releases with UAT and defects, SLA contracts, timesheets, the quarterly SLA review and the
 * requester's satisfaction rating on a call. References come from support_sequences (RFC, REL, CON, SLR), taken inside the transaction that creates the record.
 * A quarterly review's figures are written once and never change (a trigger), and a signed-off review cannot change at all.
 * Everything is organisation-scoped; foreign keys to people are RESTRICT because history must keep pointing at the same row after an account is anonymised.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governance_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->unique()->constrained('teams')->restrictOnDelete();
            $table->unsignedSmallInteger('weekly_capacity_minutes')->default(2400);
            $table->unsignedTinyInteger('uat_pass_percent')->default(95);
            $table->unsignedTinyInteger('defect_block_severity')->default(2);
            $table->timestamps();
        });

        Schema::create('change_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('type', 12);
            $table->unsignedTinyInteger('approvals_required')->default(1);
            $table->json('approver_roles');
            $table->timestamps();
            $table->unique(['organisation_id', 'type']);
        });

        Schema::create('releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->string('name', 160);
            $table->string('version', 40)->nullable();
            $table->text('description')->nullable();
            $table->string('status', 16)->default('planned');
            $table->date('planned_on')->nullable();
            $table->foreignId('manager_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('uat_signed_off_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('uat_signed_off_at')->nullable();
            $table->foreignId('deployment_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('deployment_approved_at')->nullable();
            $table->timestamp('deployed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'planned_on']);
        });

        Schema::create('change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->string('title', 200);
            $table->text('description');
            $table->string('type', 12);
            $table->string('status', 16)->default('draft');
            $table->unsignedTinyInteger('risk')->default(2);
            $table->unsignedTinyInteger('impact')->default(2);
            $table->text('risk_assessment')->nullable();
            $table->text('impact_assessment')->nullable();
            $table->text('backout_plan')->nullable();
            $table->text('test_plan')->nullable();
            $table->timestamp('window_start')->nullable();
            $table->timestamp('window_end')->nullable();
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('implementer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('release_id')->nullable()->constrained('releases')->restrictOnDelete();
            $table->unsignedTinyInteger('approvals_required')->default(1);
            $table->unsignedSmallInteger('approval_round')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('implemented_at')->nullable();
            $table->string('outcome', 24)->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'requester_id', 'status']);
            $table->index(['organisation_id', 'window_start', 'window_end']);
            $table->index(['organisation_id', 'release_id']);
            $table->index(['organisation_id', 'outcome', 'reviewed_at']);
        });

        Schema::create('change_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('change_request_id')->constrained('change_requests')->restrictOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->unique(['change_request_id', 'asset_id']);
            $table->index(['organisation_id', 'asset_id']);
        });

        Schema::create('change_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('change_request_id')->constrained('change_requests')->restrictOnDelete();
            $table->foreignId('support_call_id')->constrained('support_calls')->restrictOnDelete();
            $table->unique(['change_request_id', 'support_call_id']);
        });

        Schema::create('change_problems', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('change_request_id')->constrained('change_requests')->restrictOnDelete();
            $table->foreignId('problem_id')->constrained('problems')->restrictOnDelete();
            $table->unique(['change_request_id', 'problem_id']);
        });

        Schema::create('change_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('change_request_id')->constrained('change_requests')->restrictOnDelete();
            $table->foreignId('approver_id')->constrained('users')->restrictOnDelete();
            $table->string('decision', 10);
            $table->unsignedSmallInteger('round')->default(1);
            $table->text('comment')->nullable();
            $table->timestamp('decided_at');
            $table->unique(['change_request_id', 'round', 'approver_id']);
        });

        Schema::create('uat_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('release_id')->constrained('releases')->restrictOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('title', 200);
            $table->text('steps');
            $table->text('expected');
            $table->boolean('required')->default(true);
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['release_id', 'number']);
        });

        Schema::create('uat_executions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('uat_case_id')->constrained('uat_cases')->restrictOnDelete();
            $table->string('result', 10);
            $table->foreignId('executed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('executed_at');
            $table->text('notes')->nullable();
            $table->index(['uat_case_id', 'id']);
        });

        Schema::create('defects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('release_id')->constrained('releases')->restrictOnDelete();
            $table->foreignId('uat_execution_id')->nullable()->constrained('uat_executions')->restrictOnDelete();
            $table->foreignId('support_call_id')->nullable()->constrained('support_calls')->restrictOnDelete();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('severity')->default(3);
            $table->string('status', 12)->default('open');
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['organisation_id', 'release_id', 'status']);
        });

        Schema::create('sla_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->string('vendor', 160);
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->string('status', 12)->default('draft');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedSmallInteger('renewal_notice_days')->default(90);
            $table->unsignedBigInteger('monthly_fee_cents')->default(0);
            $table->foreignId('sla_policy_id')->nullable()->constrained('sla_policies')->restrictOnDelete();
            $table->foreignId('manager_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status', 'ends_on']);
        });

        Schema::create('contract_service_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('sla_contract_id')->constrained('sla_contracts')->restrictOnDelete();
            $table->string('metric', 16);
            $table->unsignedSmallInteger('target_basis_points');
            $table->unsignedSmallInteger('credit_basis_points')->default(0);
            $table->unsignedSmallInteger('credit_cap_basis_points')->default(0);
            $table->unique(['sla_contract_id', 'metric']);
        });

        Schema::create('timesheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->date('week_start');
            $table->string('status', 10)->default('draft');
            $table->unsignedInteger('total_minutes')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'user_id', 'week_start']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'week_start']);
        });

        Schema::create('timesheet_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('timesheet_id')->constrained('timesheets')->restrictOnDelete();
            $table->date('work_date');
            $table->unsignedSmallInteger('minutes');
            $table->string('activity', 16);
            $table->foreignId('sla_contract_id')->nullable()->constrained('sla_contracts')->restrictOnDelete();
            $table->foreignId('support_call_id')->nullable()->constrained('support_calls')->restrictOnDelete();
            $table->string('notes', 500)->nullable();
            $table->index(['timesheet_id', 'work_date']);
            $table->index(['organisation_id', 'sla_contract_id']);
        });

        Schema::create('sla_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('quarter');
            $table->unsignedSmallInteger('version')->default(1);
            $table->string('status', 10)->default('draft');
            $table->date('period_start');
            $table->date('period_end');
            $table->json('metrics');
            $table->json('narrative');
            $table->foreignId('generated_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('generated_at');
            $table->foreignId('signed_off_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('signed_off_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->unique(['organisation_id', 'year', 'quarter', 'version']);
            $table->index(['organisation_id', 'year', 'quarter']);
        });

        Schema::table('support_calls', function (Blueprint $table) {
            $table->unsignedTinyInteger('satisfaction')->nullable();
            $table->string('satisfaction_comment', 1000)->nullable();
            $table->timestamp('satisfaction_at')->nullable();
            $table->index(['organisation_id', 'satisfaction_at']);
        });

        $this->guardReviews();
    }

    private function guardReviews(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared("CREATE OR REPLACE FUNCTION sla_reviews_guard() RETURNS trigger AS \$\$ BEGIN IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'a quarterly review cannot be deleted'; END IF; IF OLD.status = 'signed_off' THEN RAISE EXCEPTION 'a signed-off review cannot change'; END IF; IF NEW.metrics::text IS DISTINCT FROM OLD.metrics::text THEN RAISE EXCEPTION 'the figures of a review never change'; END IF; RETURN NEW; END; \$\$ LANGUAGE plpgsql");
            DB::unprepared('CREATE TRIGGER sla_reviews_guard BEFORE UPDATE OR DELETE ON sla_reviews FOR EACH ROW EXECUTE FUNCTION sla_reviews_guard()');

            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::unprepared("CREATE TRIGGER sla_reviews_no_delete BEFORE DELETE ON sla_reviews FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a quarterly review cannot be deleted'");
            DB::unprepared("CREATE TRIGGER sla_reviews_signed_off BEFORE UPDATE ON sla_reviews FOR EACH ROW IF OLD.status = 'signed_off' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'a signed-off review cannot change'; END IF");
            DB::unprepared("CREATE TRIGGER sla_reviews_figures BEFORE UPDATE ON sla_reviews FOR EACH ROW IF NOT (NEW.metrics <=> OLD.metrics) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'the figures of a review never change'; END IF");

            return;
        }

        DB::unprepared("CREATE TRIGGER sla_reviews_no_delete BEFORE DELETE ON sla_reviews BEGIN SELECT RAISE(ABORT, 'a quarterly review cannot be deleted'); END");
        DB::unprepared("CREATE TRIGGER sla_reviews_signed_off BEFORE UPDATE ON sla_reviews WHEN OLD.status = 'signed_off' BEGIN SELECT RAISE(ABORT, 'a signed-off review cannot change'); END");
        DB::unprepared("CREATE TRIGGER sla_reviews_figures BEFORE UPDATE ON sla_reviews WHEN NEW.metrics IS NOT OLD.metrics BEGIN SELECT RAISE(ABORT, 'the figures of a review never change'); END");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS sla_reviews_guard ON sla_reviews');
            DB::unprepared('DROP FUNCTION IF EXISTS sla_reviews_guard()');
        } else {
            foreach (['sla_reviews_no_delete', 'sla_reviews_signed_off', 'sla_reviews_figures'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }

        Schema::table('support_calls', function (Blueprint $table) {
            $table->dropIndex(['organisation_id', 'satisfaction_at']);
            $table->dropColumn(['satisfaction', 'satisfaction_comment', 'satisfaction_at']);
        });

        foreach (['sla_reviews', 'timesheet_entries', 'timesheets', 'contract_service_levels', 'sla_contracts', 'defects', 'uat_executions', 'uat_cases', 'change_approvals', 'change_problems', 'change_calls', 'change_assets', 'change_requests', 'releases', 'change_policies', 'governance_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
