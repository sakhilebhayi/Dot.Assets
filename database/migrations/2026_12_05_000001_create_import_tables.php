<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2: controlled imports. A batch is one uploaded file moving through upload, mapping, validation, approval and apply. `batch_key` (file fingerprint plus
 * kind) is unique per organisation while the batch is live and is cleared when it ends without applying, so a double click or a retry can never import the
 * same file twice, but a rejected or rolled-back file can be tried again. Issues hold the row-level report (capped); effects hold what an applied batch
 * did, so it can be rolled back; financial lines are the imported financial register that reconciliation (P4) reads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_mapping_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('kind', 24);
            $table->string('name', 120);
            $table->json('mapping');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organisation_id', 'kind', 'name']);
        });

        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('kind', 24);
            $table->string('status', 24)->default('uploaded');
            $table->string('original_name', 190);
            $table->string('stored_path', 190);
            $table->string('file_hash', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->string('format', 8);
            $table->string('sheet', 120)->nullable();
            $table->json('headers')->nullable();
            $table->json('mapping')->nullable();
            $table->json('options')->nullable();
            $table->string('batch_key', 80)->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->unsignedInteger('warning_rows')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->unsignedInteger('create_count')->default(0);
            $table->unsignedInteger('update_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('issue_count')->default(0);
            $table->unsignedInteger('progress_done')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->string('phase', 40)->nullable();
            $table->string('message', 500)->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('rolled_back_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'batch_key']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'created_at']);
        });

        Schema::create('import_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->string('severity', 8);
            $table->string('code', 40);
            $table->string('field', 48)->nullable();
            $table->string('message', 300);
            $table->string('value', 120)->nullable();
            $table->index(['batch_id', 'row_number']);
            $table->index(['batch_id', 'severity']);
        });

        Schema::create('import_effects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->string('subject_type', 24);
            $table->unsignedBigInteger('subject_id');
            $table->string('action', 8);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->unsignedBigInteger('last_change_id')->nullable();
            $table->index(['batch_id', 'id']);
            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('financial_register_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->date('as_at');
            $table->string('asset_number', 40);
            $table->string('description', 255)->nullable();
            $table->date('acquisition_date')->nullable();
            $table->bigInteger('cost_cents')->default(0);
            $table->bigInteger('accumulated_depreciation_cents')->default(0);
            $table->bigInteger('carrying_value_cents')->default(0);
            $table->string('gl_account', 40)->nullable();
            $table->string('cost_centre_code', 32)->nullable();
            $table->boolean('disposed')->default(false);
            $table->index(['organisation_id', 'batch_id']);
            $table->index(['organisation_id', 'asset_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_register_lines');
        Schema::dropIfExists('import_effects');
        Schema::dropIfExists('import_issues');
        Schema::dropIfExists('import_batches');
        Schema::dropIfExists('import_mapping_templates');
    }
};
