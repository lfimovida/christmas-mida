<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100391 Slice 2 (PR-2). Why the ticket was handed to a human: a closed code from
 * TicketEscalation::REASONS, written once together with escalated_at. Nullable, no backfill:
 * tickets escalated before this keep NULL and their mida_automation record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->string('escalation_reason', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            $table->dropColumn('escalation_reason');
        });
    }
};
