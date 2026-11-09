<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100391 Slice 2 (PR-1). Three nullable columns, no backfill:
 * - projectstasks_card_mode: set once at creation. `on_escalation` defers the ProjectsTasks card
 *   until a human is needed; NULL (every ticket created before this) means `immediate`.
 * - escalated_at: when the ticket was handed to a human (written from PR-2 on).
 * - closure_reason: why it was closed automatically, e.g. `no_reply` (PR-4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->string('projectstasks_card_mode', 20)->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->string('closure_reason', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropColumn(['projectstasks_card_mode', 'escalated_at', 'closure_reason']);
        });
    }
};
