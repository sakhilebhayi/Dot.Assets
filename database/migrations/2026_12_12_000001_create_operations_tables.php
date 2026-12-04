<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P9: the notification engine (preferences, organisation rules, a delivery log), maintenance (plans and work orders), availability (probes and outages), storage
 * (quotas, retention), capacity (daily snapshots), the security log, and the organisation's own currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('category', 20);
            $table->boolean('mail')->default(true);
            $table->boolean('in_app')->default(true);
            $table->string('digest', 8)->default('off');
            $table->string('quiet_from', 5)->nullable();
            $table->string('quiet_until', 5)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'category']);
        });

        Schema::create('notification_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('type', 60);
            $table->boolean('in_app')->default(true);
            $table->boolean('mail')->default(true);
            $table->timestamps();

            $table->unique(['organisation_id', 'type']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('type', 60);
            $table->string('channel', 12);
            $table->string('status', 8);
            $table->string('error', 60)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organisation_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('maintenance_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('name', 160);
            $table->foreignId('asset_id')->nullable()->constrained('assets')->restrictOnDelete();
            $table->foreignId('asset_category_id')->nullable()->constrained('asset_categories')->restrictOnDelete();
            $table->unsignedSmallInteger('interval_days');
            $table->date('last_done_on')->nullable();
            $table->date('next_due_on');
            $table->boolean('active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['organisation_id', 'active', 'next_due_on']);
            $table->index(['organisation_id', 'asset_id']);
        });

        Schema::create('work_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('reference', 20);
            $table->foreignId('maintenance_plan_id')->nullable()->constrained('maintenance_plans')->restrictOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->restrictOnDelete();
            $table->unsignedBigInteger('support_call_id')->nullable();
            $table->string('title', 160);
            $table->string('status', 12)->default('open');
            $table->date('due_on');
            $table->timestamp('started_at')->nullable();
            $table->date('completed_on')->nullable();
            $table->unsignedBigInteger('cost_cents')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['organisation_id', 'reference']);
            $table->index(['organisation_id', 'status', 'due_on']);
            $table->index(['organisation_id', 'asset_id']);
            $table->index(['organisation_id', 'maintenance_plan_id']);
        });

        Schema::create('availability_probes', function (Blueprint $table) {
            $table->id();
            $table->timestamp('recorded_at')->index();
            $table->boolean('ok')->default(true);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->string('source', 20)->default('heartbeat');
        });

        Schema::create('outages', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);
            $table->string('source', 10)->default('manual');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('summary', 300);
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['started_at', 'ended_at']);
        });

        Schema::create('capacity_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('taken_on')->unique();
            $table->unsignedBigInteger('db_bytes');
            $table->unsignedBigInteger('wal_bytes')->default(0);
            $table->unsignedBigInteger('storage_bytes')->default(0);
            $table->json('tables');
            $table->timestamps();
        });

        Schema::create('storage_quotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->unique()->constrained('teams')->restrictOnDelete();
            $table->unsignedBigInteger('quota_bytes');
            $table->timestamps();
        });

        Schema::create('retention_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->string('category', 30);
            $table->unsignedSmallInteger('days')->default(0);
            $table->timestamps();

            $table->unique(['organisation_id', 'category']);
        });

        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->nullable()->constrained('teams')->restrictOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('kind', 24);
            $table->string('detail', 190)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organisation_id', 'created_at']);
            $table->index(['kind', 'created_at']);
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->string('currency_code', 3)->default('ZAR');
            $table->string('currency_symbol', 4)->default('R');
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->dropColumn(['currency_code', 'currency_symbol']);
        });

        foreach (['security_events', 'retention_settings', 'storage_quotas', 'capacity_snapshots', 'outages', 'availability_probes', 'work_orders', 'maintenance_plans', 'notification_deliveries', 'notification_rules', 'notification_preferences'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
