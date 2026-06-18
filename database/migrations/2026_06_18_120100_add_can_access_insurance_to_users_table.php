<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user toggle that controls whether a user may access the insurance
 * (seguros) side of the platform. Defaults to TRUE so every existing user keeps
 * exactly the access they have today (insurance access was purely role-based
 * before this column existed). Credit-only users in the Gestor(a) de Crédito
 * structure are created with this set to FALSE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('can_access_insurance')->default(true)->after('is_interno');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('can_access_insurance');
        });
    }
};
