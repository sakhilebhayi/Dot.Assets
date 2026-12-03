<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1: the asset register. Money is integer cents. The verification columns (status, last and next date, history) arrive with verification (P3), the
 * custom fields and attachments with documents (P10): a column is added when a feature uses it, not before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('asset_number', 40);
            $table->string('barcode', 80)->nullable();
            $table->string('rfid_tag', 80)->nullable();
            $table->string('serial_number', 120)->nullable();
            $table->string('description', 255);
            $table->foreignId('category_id')->nullable()->constrained('asset_categories')->restrictOnDelete();
            $table->string('manufacturer', 120)->nullable();
            $table->string('model', 120)->nullable();
            $table->date('acquisition_date')->nullable();
            $table->unsignedBigInteger('acquisition_cost_cents')->default(0);
            $table->unsignedBigInteger('current_value_cents')->default(0);
            $table->string('depreciation_method', 20)->default('none');
            $table->unsignedSmallInteger('useful_life_months')->nullable();
            $table->unsignedBigInteger('salvage_value_cents')->default(0);
            $table->string('financial_reference', 80)->nullable();
            $table->string('gl_account', 40)->nullable();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('cost_centres')->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->foreignId('previous_location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->foreignId('custodian_id')->nullable()->constrained('custodians')->restrictOnDelete();
            $table->foreignId('previous_custodian_id')->nullable()->constrained('custodians')->restrictOnDelete();
            $table->string('status', 20)->default('active');
            $table->string('condition', 20)->default('good');
            $table->string('ownership', 20)->default('owned');
            $table->string('lifecycle', 24)->default('planned');
            $table->string('supplier', 160)->nullable();
            $table->string('purchase_order', 80)->nullable();
            $table->string('invoice_reference', 80)->nullable();
            $table->date('warranty_expires_on')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('pending_approval')->default(false);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['organisation_id', 'asset_number']);
            $table->unique(['organisation_id', 'barcode']);
            $table->unique(['organisation_id', 'rfid_tag']);
            $table->index(['organisation_id', 'serial_number']);
            // One index per filter the register offers, each led by the organisation (the scope every query carries).
            $table->index(['organisation_id', 'lifecycle']);
            $table->index(['organisation_id', 'department_id']);
            $table->index(['organisation_id', 'cost_centre_id']);
            $table->index(['organisation_id', 'location_id']);
            $table->index(['organisation_id', 'category_id']);
            $table->index(['organisation_id', 'custodian_id']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'condition']);
            $table->index(['organisation_id', 'archived_at']);
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->string('kind', 24);
            $table->json('payload');
            $table->string('reason', 500);
            $table->string('status', 16)->default('pending');
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();
            $table->index(['organisation_id', 'status']);
            $table->index(['asset_id', 'status']);
            $table->index(['organisation_id', 'proposed_by']);
        });

        Schema::create('asset_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('field', 48);
            $table->text('previous_value')->nullable();
            $table->text('new_value')->nullable();
            $table->string('source', 24);
            $table->string('reason', 500)->nullable();
            $table->string('approval_status', 16)->nullable();
            $table->foreignId('approval_request_id')->nullable()->constrained('approval_requests')->restrictOnDelete();
            $table->unsignedBigInteger('audit_entry_id')->nullable();
            $table->timestamp('created_at', 6)->useCurrent();
            $table->index(['asset_id', 'id']);
            $table->index(['organisation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_changes');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('assets');
    }
};
