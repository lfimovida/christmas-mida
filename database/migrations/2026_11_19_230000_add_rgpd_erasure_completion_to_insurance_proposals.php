<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1773 (review F2) — the insurance RGPD erasure is complete only when every
 * step succeeded (files off the disks, the Mida purged): `completed_at`. Until
 * then the card keeps offering it and a retry needs what the first attempt
 * read before anonymising (the people's emails, phones and full names, and the
 * Mida ids): `plan`, encrypted, cleared on completion.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_proposals', function (Blueprint $table) {
            $table->timestamp('rgpd_erasure_completed_at')->nullable();
            $table->text('rgpd_erasure_plan')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('insurance_proposals', function (Blueprint $table) {
            $table->dropColumn(['rgpd_erasure_completed_at', 'rgpd_erasure_plan']);
        });
    }
};
