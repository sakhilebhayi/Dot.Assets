<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Real data about InfoDot sign-in: a person's last InfoDot sign-in, and when InfoDot said a company is verified.
 * Set only by the sign-in path; nothing else writes either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('infodot_signed_in_at')->nullable();
        });

        Schema::table('teams', function (Blueprint $table) {
            $table->timestamp('infodot_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('teams', fn (Blueprint $table) => $table->dropColumn('infodot_verified_at'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('infodot_signed_in_at'));
    }
};
