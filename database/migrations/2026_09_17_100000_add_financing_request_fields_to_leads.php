<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100248 — the public financing form (/financiamento) creates a LEAD, not a
 * credit process. What the visitor asked for (capital + financing type) lives
 * on the lead until someone converts it, and `capture_channel` marks the leads
 * that came from that form (metadata only — visibility follows the general pool
 * rule, LF-100251).
 *
 * Additive and nullable: existing leads keep every value and simply have no
 * channel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('capture_channel', 32)->nullable()->after('source');
            // Same precision as funding_proposals.requested_capital, where it ends up.
            $table->decimal('requested_capital', 15, 2)->nullable()->after('interest');
            $table->string('financing_type', 64)->nullable()->after('requested_capital');
            $table->index('capture_channel');
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['capture_channel']);
            $table->dropColumn(['capture_channel', 'requested_capital', 'financing_type']);
        });
    }
};
