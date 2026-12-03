<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P1: the organisation structure. An organisation is an InfoDot company, so `organisation_id` points at `teams`. Every row carries it, and every model
 * filters on it (App\Models\Concerns\BelongsToOrganisation). Rows are archived, never deleted, so history always resolves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name', 160);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'code']);
        });

        Schema::create('cost_centres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name', 160);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'code']);
            $table->index(['organisation_id', 'department_id']);
        });

        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name', 160);
            $table->unsignedTinyInteger('depth')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'code']);
            $table->index(['organisation_id', 'parent_id']);
        });

        Schema::create('asset_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name', 160);
            $table->string('asset_class', 80)->nullable();
            $table->unsignedSmallInteger('useful_life_months')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'code']);
        });

        Schema::create('custodians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('name', 160);
            $table->string('email', 190)->nullable();
            $table->string('employee_number', 40)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->index(['organisation_id', 'department_id']);
            $table->index(['organisation_id', 'name']);
        });

        Schema::create('role_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('role', 40);
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('cost_centre_id')->nullable()->constrained('cost_centres')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['organisation_id', 'user_id']);
            // Null never equals null in a unique index, so the same role with the same (empty) scope is also refused by RoleAssignments::assign().
            $table->unique(['organisation_id', 'user_id', 'role', 'department_id', 'cost_centre_id'], 'role_assignments_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_assignments');
        Schema::dropIfExists('custodians');
        Schema::dropIfExists('asset_categories');
        Schema::dropIfExists('locations');
        Schema::dropIfExists('cost_centres');
        Schema::dropIfExists('departments');
    }
};
