<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-101093 — the last send of this RGPD request did not go out (the relay
 * refused it, the template broke, or the email type is switched off): the
 * proposal_email_logs row that records it. The reason, the attempts and the
 * «type switched off» mark stay on that row (one source of truth); the
 * consent only points to it, so the staff card can tell «failed» from «not
 * sent yet». Null = no failed send pending (existing rows keep null). No FK
 * (MyISAM on dev/prod).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->unsignedBigInteger('send_failure_log_id')->nullable()->after('sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn('send_failure_log_id');
        });
    }
};
