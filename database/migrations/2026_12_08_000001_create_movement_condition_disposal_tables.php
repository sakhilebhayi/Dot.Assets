<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P5: movement, condition and disposal.
 *
 * A movement moves one or more assets to a new department, cost centre, location and/or custodian: requested, approved by someone else, moved, then
 * confirmed at the other end by scanning the assets, and only then does the register change (through AssetChanges). `open_asset_id` on a movement line holds
 * the asset's id while its movement is open and is emptied when it closes; the unique index on it is what stops one asset being in two open movements, whatever
 * two requests do at the same moment. The same device keeps one open disposal per asset.
 *
 * A condition assessment is a dated, never-edited record; the asset's own condition and `last_assessed_on` follow the newest one.
 * `last_verified_at` on the asset follows the newest present scan of P3, so "last verified" and the stale-verification check read a column, not a join.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->string('status', 16)->default('requested');
            $table->string('reason', 500);
            $table->date('planned_on');
            $table->date('expected_arrival_on')->nullable();
            $table->foreignId('to_department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('to_cost_centre_id')->nullable()->constrained('cost_centres')->restrictOnDelete();
            $table->foreignId('to_location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->foreignId('to_custodian_id')->nullable()->constrained('custodians')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->boolean('received_on_behalf')->default(false);
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_note', 500)->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'status', 'expected_arrival_on']);
            $table->index(['organisation_id', 'requested_by']);
            $table->index(['organisation_id', 'planned_on']);
        });

        Schema::create('movement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('movement_id')->constrained('movements')->restrictOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->unsignedBigInteger('open_asset_id')->nullable();
            $table->foreignId('from_department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('from_cost_centre_id')->nullable()->constrained('cost_centres')->restrictOnDelete();
            $table->foreignId('from_location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->foreignId('from_custodian_id')->nullable()->constrained('custodians')->restrictOnDelete();
            $table->string('status', 16)->default('pending');
            $table->timestamp('scanned_at')->nullable();
            $table->foreignId('scanned_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('outcome_note', 300)->nullable();
            $table->timestamps();
            $table->unique(['movement_id', 'asset_id']);
            $table->unique('open_asset_id');
            $table->index(['organisation_id', 'asset_id']);
        });

        Schema::create('register_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('subject_type', 24);
            $table->unsignedBigInteger('subject_id');
            $table->string('original_name', 160);
            $table->string('path', 190);
            $table->string('mime', 40);
            $table->unsignedInteger('size_bytes');
            $table->string('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['subject_type', 'subject_id', 'sha256']);
            $table->index(['organisation_id', 'subject_type', 'subject_id']);
        });

        Schema::create('condition_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->string('condition', 20);
            $table->string('previous_condition', 20)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('assessed_by')->constrained('users')->restrictOnDelete();
            $table->date('assessed_on');
            $table->boolean('deteriorated')->default(false);
            $table->timestamps();
            $table->index(['asset_id', 'assessed_on']);
            $table->index(['organisation_id', 'assessed_on']);
            $table->index(['organisation_id', 'condition']);
            $table->index(['organisation_id', 'deteriorated']);
        });

        Schema::create('condition_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('assessment_id')->constrained('condition_assessments')->restrictOnDelete();
            $table->string('path', 190);
            $table->string('mime', 24);
            $table->unsignedInteger('size_bytes');
            $table->string('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['assessment_id', 'sha256']);
        });

        Schema::create('register_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->unique()->constrained('teams')->restrictOnDelete();
            $table->unsignedTinyInteger('deterioration_steps')->default(2);
            $table->unsignedSmallInteger('default_assessment_months')->default(12);
            $table->unsignedSmallInteger('stale_verification_months')->default(12);
            $table->boolean('disposal_needs_finance')->default(true);
            $table->json('condition_labels')->nullable();
            $table->json('condition_disabled')->nullable();
            $table->timestamps();
        });

        Schema::create('disposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->unsignedBigInteger('open_asset_id')->nullable();
            $table->string('status', 16)->default('requested');
            $table->string('method', 20);
            $table->string('reason', 500);
            $table->date('disposal_on');
            $table->unsignedBigInteger('proceeds_cents')->default(0);
            $table->string('recipient', 160)->nullable();
            $table->boolean('write_off')->default(false);
            $table->unsignedBigInteger('carrying_value_cents')->nullable();
            $table->bigInteger('gain_loss_cents')->nullable();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('asset_decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('asset_decided_at')->nullable();
            $table->string('asset_decision_note', 500)->nullable();
            $table->foreignId('finance_decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('finance_decided_at')->nullable();
            $table->string('finance_decision_note', 500)->nullable();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_note', 500)->nullable();
            $table->unsignedBigInteger('exception_id')->nullable()->unique();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->unique('open_asset_id');
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'method']);
            $table->index(['organisation_id', 'disposal_on']);
            $table->index('asset_id');
        });

        Schema::table('asset_categories', function (Blueprint $table) {
            $table->unsignedSmallInteger('assessment_interval_months')->nullable();
        });

        Schema::table('assets', function (Blueprint $table) {
            $table->date('last_assessed_on')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->index(['organisation_id', 'last_assessed_on']);
            $table->index(['organisation_id', 'last_verified_at']);
        });

        // Assets already verified by P3 scans: the newest present scan of each.
        DB::statement("UPDATE assets SET last_verified_at = (SELECT MAX(r.verified_at) FROM verification_records r WHERE r.asset_id = assets.id AND r.outcome = 'present')");
    }

    public function down(): void
    {
        Schema::table('assets', function (Blueprint $table) {
            $table->dropIndex(['organisation_id', 'last_assessed_on']);
            $table->dropIndex(['organisation_id', 'last_verified_at']);
            $table->dropColumn(['last_assessed_on', 'last_verified_at']);
        });
        Schema::table('asset_categories', fn (Blueprint $table) => $table->dropColumn('assessment_interval_months'));
        Schema::dropIfExists('disposals');
        Schema::dropIfExists('register_settings');
        Schema::dropIfExists('condition_photos');
        Schema::dropIfExists('condition_assessments');
        Schema::dropIfExists('register_documents');
        Schema::dropIfExists('movement_items');
        Schema::dropIfExists('movements');
    }
};
