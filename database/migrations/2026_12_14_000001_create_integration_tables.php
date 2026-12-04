<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P11: the integration layer (spec sections 30 and 31). API tokens belong to one organisation, every API request leaves a line, webhooks are signed and logged,
 * scheduled import sources are data (all off), and a person may confirm one number for SMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('personal_access_tokens', 'organisation_id')) {
            Schema::table('personal_access_tokens', function (Blueprint $table) {
                $table->unsignedBigInteger('organisation_id')->nullable()->index();
            });
        }

        Schema::create('api_request_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organisation_id')->index();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('method', 8);
            $table->string('path', 190);
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('duration_ms');
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['organisation_id', 'created_at']);
        });

        Schema::create('webhook_endpoints', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organisation_id')->index();
            $table->string('name', 120);
            $table->string('url', 500);
            $table->text('secret');
            $table->text('previous_secret')->nullable();
            $table->timestamp('previous_secret_expires_at')->nullable();
            $table->json('events');
            $table->boolean('active')->default(false);
            $table->unsignedInteger('failures')->default(0);
            $table->string('disabled_reason', 200)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamp('last_delivery_at')->nullable();
            $table->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organisation_id')->index();
            $table->unsignedBigInteger('endpoint_id')->index();
            $table->string('event', 80);
            $table->string('event_id', 40);
            $table->json('payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->string('error', 200)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
        });

        Schema::create('import_sources', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organisation_id')->index();
            $table->string('name', 120);
            $table->string('driver', 16);
            $table->string('kind', 40);
            $table->unsignedBigInteger('template_id')->nullable();
            $table->string('host', 190)->nullable();
            $table->unsignedSmallInteger('port')->nullable();
            $table->string('username', 120)->nullable();
            $table->string('auth', 16)->nullable();
            $table->text('secret')->nullable();
            $table->string('host_key', 190)->nullable();
            $table->string('remote_path', 300)->nullable();
            $table->string('url', 500)->nullable();
            $table->string('frequency', 16)->default('daily');
            $table->boolean('active')->default(false);
            $table->unsignedInteger('failures')->default(0);
            $table->string('last_status', 16)->nullable();
            $table->string('last_message', 300)->nullable();
            $table->string('last_hash', 64)->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->timestamps();
        });

        Schema::create('import_source_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organisation_id')->index();
            $table->unsignedBigInteger('source_id')->index();
            $table->string('status', 16);
            $table->string('message', 300)->nullable();
            $table->unsignedBigInteger('batch_id')->nullable();
            $table->unsignedBigInteger('bytes')->default(0);
            $table->timestamps();
        });

        Schema::create('sms_numbers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('number', 20);
            $table->string('code_hash', 64)->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->unsignedSmallInteger('code_attempts')->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        if (! Schema::hasColumn('notification_preferences', 'sms')) {
            Schema::table('notification_preferences', function (Blueprint $table) {
                $table->boolean('sms')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (['sms_numbers', 'import_source_runs', 'import_sources', 'webhook_deliveries', 'webhook_endpoints', 'api_request_logs'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
