<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P12: the heartbeat roll-up deferred from P9. A heartbeat every five minutes is about 105,000 rows a year. Availability is worked out from outages (not
 * from single probes), so probes older than `assets.operations.probe_days` are folded into one row per day and deleted. The first sign of life ever
 * recorded is kept in `first_at`, because "measured since" must never move forward and claim a month nobody watched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('availability_days', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->unsignedInteger('probes');
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('latency_avg_ms')->default(0);
            $table->unsignedInteger('latency_max_ms')->default(0);
            $table->timestamp('first_at');
            $table->timestamp('last_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('availability_days');
    }
};
