<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where an asset came from when another Dot platform supplied its details: a delivered line of a purchase order in Dot.Finance. A line of three laptops is
 * three assets, so each takes a unit number, and the unique index is what stops a line being registered more often than it was delivered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained('teams')->restrictOnDelete();
            $table->foreignId('asset_id')->unique()->constrained('assets')->restrictOnDelete();
            $table->string('platform', 20);
            $table->uuid('record_uuid');
            // Null once the asset was turned down, so its place can be used again.
            $table->unsignedInteger('unit_no')->nullable();
            $table->timestamps();
            $table->unique(['organisation_id', 'platform', 'record_uuid', 'unit_no'], 'asset_sources_unit_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_sources');
    }
};
