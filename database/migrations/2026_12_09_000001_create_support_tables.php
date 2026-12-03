<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P6: support calls, the service-level engine, incidents and problems.
 *
 * A call keeps its reference for life (support_sequences hands numbers out inside the transaction that creates the call, so a rolled-back call frees its number
 * and two requests never get the same one). The four SLA instants are stored, not recomputed: the evaluator and the monitoring page compare them with the
 * clock in SQL, and a pause shifts them by the business minutes it lasted. Everything is organisation-scoped; foreign keys to people are RESTRICT because the
 * history must keep pointing at the same row after an account is anonymised.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('kind', 16);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->unique(['organisation_id', 'kind']);
        });

        Schema::create('support_calendars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->unique()->constrained('teams')->restrictOnDelete();
            $table->string('working_days', 20)->default('1,2,3,4,5');
            $table->string('opens', 5)->default('08:30');
            $table->string('closes', 5)->default('16:30');
            $table->string('timezone', 40)->default('Africa/Johannesburg');
            $table->timestamps();
        });

        Schema::create('support_holidays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->date('on_date');
            $table->string('name', 100);
            $table->boolean('confirmed')->default(false);
            $table->timestamps();
            $table->unique(['organisation_id', 'on_date']);
        });

        Schema::create('sla_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('name', 80);
            $table->boolean('is_default')->default(false);
            $table->boolean('for_executives')->default(false);
            $table->boolean('continuous')->default(false);
            $table->unsignedTinyInteger('achievement_percent')->default(90);
            $table->unsignedTinyInteger('warning_percent')->default(80);
            $table->timestamps();
            $table->unique(['organisation_id', 'name']);
        });

        Schema::create('sla_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('sla_policy_id')->constrained('sla_policies')->cascadeOnDelete();
            $table->string('priority', 10);
            $table->unsignedInteger('response_minutes');
            $table->unsignedInteger('resolution_minutes');
            $table->unique(['sla_policy_id', 'priority']);
        });

        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->string('title', 200);
            $table->unsignedTinyInteger('severity')->default(2);
            $table->string('status', 12)->default('open');
            $table->text('summary')->nullable();
            $table->text('impact')->nullable();
            $table->foreignId('declared_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('declared_at');
            $table->timestamp('mitigated_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('review_summary')->nullable();
            $table->text('review_cause')->nullable();
            $table->text('review_went_well')->nullable();
            $table->text('review_improvements')->nullable();
            $table->timestamp('review_completed_at')->nullable();
            $table->foreignId('review_completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status']);
        });

        Schema::create('incident_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('incident_id')->constrained('incidents')->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->string('audience', 12)->default('internal');
            $table->text('body');
            $table->timestamp('created_at');
            $table->index(['incident_id', 'id']);
        });

        Schema::create('problems', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->string('title', 200);
            $table->text('statement');
            $table->text('impact')->nullable();
            $table->string('status', 16)->default('open');
            $table->text('root_cause')->nullable();
            $table->text('workaround')->nullable();
            $table->text('permanent_fix')->nullable();
            $table->text('preventative_action')->nullable();
            $table->text('resolution')->nullable();
            $table->timestamp('known_error_at')->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status']);
        });

        Schema::create('support_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->string('kind', 24);
            $table->string('category', 16);
            $table->string('title', 200);
            $table->text('description');
            $table->foreignId('requester_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->unsignedTinyInteger('impact');
            $table->unsignedTinyInteger('urgency');
            $table->string('priority', 10);
            $table->string('status', 20)->default('new');
            $table->unsignedTinyInteger('line')->default(1);
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('problem_id')->nullable()->constrained('problems')->restrictOnDelete();
            $table->foreignId('incident_id')->nullable()->constrained('incidents')->restrictOnDelete();
            $table->foreignId('sla_policy_id')->nullable()->constrained('sla_policies')->restrictOnDelete();
            $table->timestamp('response_due_at')->nullable();
            $table->timestamp('response_warn_at')->nullable();
            $table->timestamp('resolution_due_at')->nullable();
            $table->timestamp('resolution_warn_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('sla_paused_at')->nullable();
            $table->timestamp('response_warned_at')->nullable();
            $table->timestamp('response_breached_at')->nullable();
            $table->timestamp('resolution_warned_at')->nullable();
            $table->timestamp('resolution_breached_at')->nullable();
            $table->unsignedSmallInteger('escalation_count')->default(0);
            $table->timestamp('escalated_at')->nullable();
            $table->unsignedSmallInteger('reopen_count')->default(0);
            $table->text('resolution')->nullable();
            $table->text('root_cause')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status']);
            $table->index(['organisation_id', 'requester_id', 'status']);
            $table->index(['organisation_id', 'assigned_to', 'status']);
            $table->index(['organisation_id', 'line', 'status']);
            $table->index(['organisation_id', 'status', 'resolution_due_at']);
            $table->index(['organisation_id', 'status', 'response_due_at']);
            $table->index(['organisation_id', 'created_at']);
            $table->index(['organisation_id', 'resolved_at']);
            $table->index(['organisation_id', 'problem_id']);
            $table->index(['organisation_id', 'incident_id']);
        });

        Schema::create('support_call_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('support_call_id')->constrained('support_calls')->restrictOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->unique(['support_call_id', 'asset_id']);
            $table->index(['organisation_id', 'asset_id']);
        });

        Schema::create('support_call_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('support_call_id')->constrained('support_calls')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('visibility', 10)->default('public');
            $table->text('body')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at');
            $table->index(['support_call_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['support_call_events', 'support_call_assets', 'support_calls', 'problems', 'incident_updates', 'incidents', 'sla_targets', 'sla_policies', 'support_holidays', 'support_calendars', 'support_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
