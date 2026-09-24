<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 2 (inbound) adjustments to the whatsapp_messages ledger (LF-152):
     *
     * 1. wa_message_id becomes UNIQUE — the Meta message id (wamid) is the
     *    idempotency key of the whole webhook pipeline: Meta redelivers
     *    webhooks, so ingesting the same wamid twice must be impossible at the
     *    database level, not just in code. Nullable stays allowed (outbound
     *    rows are created before Meta assigns an id, and MySQL/MariaDB permit
     *    multiple NULLs in a unique index).
     *
     * 2. type_key becomes NULLABLE — inbound client messages are not tied to a
     *    notification type; only outbound template sends (and manual replies)
     *    carry one.
     */
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex(['wa_message_id']);
            $table->unique('wa_message_id');
            $table->string('type_key')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropUnique(['wa_message_id']);
            $table->index('wa_message_id');
            $table->string('type_key')->nullable(false)->change();
        });
    }
};
