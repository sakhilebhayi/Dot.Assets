<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P3: verification. A project says what is being verified (a department, a location with everything inside it, a cost centre), when, and by whom.
 * A record is one scan result and is never changed or deleted: a later scan of the same asset in the same project makes the earlier record
 * not current. `idempotency_key` (made on the device) is unique per organisation, so a retry or a replay after a lost connection can never
 * count a scan twice. A discrepancy is where a record disagrees with the register; the register changes only when someone else accepts it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verification_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->string('status', 16)->default('draft');
            $table->date('period_start');
            $table->date('period_end');
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('cost_centres')->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('activated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->unsignedInteger('expected_count')->nullable();
            $table->timestamps();
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'period_end']);
        });

        Schema::create('verification_project_verifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('project_id')->constrained('verification_projects')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('verification_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('project_id')->constrained('verification_projects')->restrictOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->restrictOnDelete();
            $table->string('scanned_code', 120);
            $table->string('outcome', 16);
            $table->boolean('is_current')->default(true);
            $table->foreignId('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->string('observed_condition', 20)->nullable();
            $table->boolean('custodian_confirmed')->nullable();
            $table->foreignId('observed_custodian_id')->nullable()->constrained('custodians')->restrictOnDelete();
            $table->string('notes', 500)->nullable();
            $table->foreignId('verified_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at');
            $table->timestamp('received_at');
            $table->string('device_id', 64);
            $table->string('idempotency_key', 64);
            $table->json('expected')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'idempotency_key']);
            $table->index(['project_id', 'asset_id', 'is_current']);
            $table->index(['project_id', 'outcome', 'is_current']);
            $table->index(['project_id', 'verified_by']);
        });

        Schema::create('verification_discrepancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('project_id')->constrained('verification_projects')->restrictOnDelete();
            $table->foreignId('record_id')->nullable()->constrained('verification_records')->restrictOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained('assets')->restrictOnDelete();
            $table->string('type', 32);
            $table->json('detail')->nullable();
            $table->string('status', 16)->default('open');
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->boolean('register_changed')->default(false);
            $table->timestamps();
            $table->index(['project_id', 'status']);
            $table->index(['project_id', 'type']);
            $table->index('asset_id');
        });

        Schema::create('verification_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('record_id')->constrained('verification_records')->restrictOnDelete();
            $table->string('path', 190);
            $table->string('mime', 24);
            $table->unsignedInteger('size_bytes');
            $table->string('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['record_id', 'sha256']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verification_photos');
        Schema::dropIfExists('verification_discrepancies');
        Schema::dropIfExists('verification_records');
        Schema::dropIfExists('verification_project_verifiers');
        Schema::dropIfExists('verification_projects');
    }
};
