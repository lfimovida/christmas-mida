<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Persist the policyholder name (Tomador) carried by every RVS file. Until
     * now it was read transiently for unmatched-row reporting and discarded —
     * which left the reminders/at-risk lists showing only policy numbers. With
     * the name stored, both lists become human-readable ("call this client").
     */
    public function up(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            $table->string('holder_name')->nullable()->after('taxpayer_number');
        });
    }

    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            $table->dropColumn('holder_name');
        });
    }
};
