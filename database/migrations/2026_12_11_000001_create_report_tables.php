<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P8: saved reports (the choices a person made in the report builder, never SQL) and their schedules (data only: delivery by e-mail starts with P9).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('report_key', 60);
            $table->json('spec');
            $table->boolean('shared')->default(false);
            $table->timestamps();

            $table->index(['organisation_id', 'user_id']);
            $table->index(['organisation_id', 'shared']);
            $table->unique(['organisation_id', 'user_id', 'name']);
        });

        Schema::create('report_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('saved_report_id')->constrained('saved_reports')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('frequency', 12);
            $table->string('format', 8)->default('csv');
            $table->boolean('active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();

            $table->index(['organisation_id', 'active']);
            $table->unique(['saved_report_id', 'created_by']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_schedules');
        Schema::dropIfExists('saved_reports');
    }
};
