<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P10: the document library (versions, categories, removal) on the existing register_documents table, condition grades and the assessment's grade, and the automation
 * engine (one rule per check per organisation, and a log of every run).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('register_documents', function (Blueprint $table) {
            $table->string('title', 160)->nullable();
            $table->string('category', 24)->nullable();
            $table->string('notes', 500)->nullable();
            // Versions of one document share a key; the newest has superseded_at null. Rows from before P10 have no key and are their own single version.
            $table->string('document_key', 36)->nullable();
            $table->unsignedSmallInteger('version')->default(1);
            $table->timestamp('superseded_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('removed_reason', 300)->nullable();
            $table->index(['organisation_id', 'document_key']);
            $table->index(['organisation_id', 'removed_at']);
        });

        // The mime of a Word or Excel file is longer than the 40 characters the first design allowed.
        Schema::table('register_documents', fn (Blueprint $table) => $table->string('mime', 100)->change());

        Schema::table('register_settings', function (Blueprint $table) {
            // [{key, label, base}]: extra grades an organisation may assess with; each stands for one of the fixed conditions.
            $table->json('condition_grades')->nullable();
        });

        Schema::table('condition_assessments', function (Blueprint $table) {
            $table->string('grade', 40)->nullable();
        });

        Schema::create('automation_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('check_key', 40);
            $table->boolean('active')->default(false);
            $table->unsignedSmallInteger('threshold')->default(1);
            $table->unsignedSmallInteger('param')->nullable();
            $table->unsignedTinyInteger('failures')->default(0);
            $table->foreignId('enabled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('last_period', 16)->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'check_key']);
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('rule_id')->constrained('automation_rules')->restrictOnDelete();
            $table->string('check_key', 40);
            $table->string('period_key', 16);
            // The claim is the period for a real run and null for a dry run, so a period can be claimed once and dry runs repeat.
            $table->string('claim', 16)->nullable();
            $table->boolean('dry_run')->default(false);
            $table->string('status', 10);
            $table->unsignedInteger('found')->default(0);
            $table->unsignedInteger('told')->default(0);
            $table->string('summary', 500)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unique(['rule_id', 'claim']);
            $table->index(['organisation_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automation_rules');
        Schema::table('condition_assessments', fn (Blueprint $table) => $table->dropColumn('grade'));
        Schema::table('register_settings', fn (Blueprint $table) => $table->dropColumn('condition_grades'));
        Schema::table('register_documents', function (Blueprint $table) {
            $table->dropForeign(['removed_by']);
            $table->dropIndex(['organisation_id', 'document_key']);
            $table->dropIndex(['organisation_id', 'removed_at']);
            $table->dropColumn(['title', 'category', 'notes', 'document_key', 'version', 'superseded_at', 'removed_at', 'removed_by', 'removed_reason']);
        });
    }
};
