<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1551 — a mailbox summary can read emails that are not linked to a
 * process (index rows, text read live from the mail server). Their source
 * link has no process: proposal_id NULL. Retention of those summaries follows
 * the mailbox index (MailboxRetention → EmailAiSummary::purgeIndexSources).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_ai_summary_sources', function (Blueprint $table) {
            $table->unsignedBigInteger('proposal_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Summaries of unlinked emails cannot be represented without a process.
        $ids = DB::table('email_ai_summary_sources')->whereNull('proposal_id')->pluck('summary_id')->unique()->all();
        DB::table('email_ai_summaries')->whereIn('id', $ids)->delete();
        DB::table('email_ai_summary_sources')->whereIn('summary_id', $ids)->delete();
        Schema::table('email_ai_summary_sources', function (Blueprint $table) {
            $table->unsignedBigInteger('proposal_id')->nullable(false)->change();
        });
    }
};
