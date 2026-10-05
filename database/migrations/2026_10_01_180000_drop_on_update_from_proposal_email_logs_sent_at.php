<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100448: on the deployed servers proposal_email_logs.sent_at carries
 * ON UPDATE CURRENT_TIMESTAMP (the create migration only declares a plain
 * timestamp; older MariaDB defaults added it). With the database clock in UTC,
 * any UPDATE of a row rewrites sent_at an hour back in summer — which is what
 * the second write storing a Message-ID did to every bank send and note email.
 *
 * The column is pinned to a plain DEFAULT CURRENT_TIMESTAMP (a no-op where it
 * already is), and the rows that write shifted get their send time back from
 * created_at, which is written in the same statement as the original sent_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        DB::statement('ALTER TABLE proposal_email_logs MODIFY sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');

        DB::table('proposal_email_logs')
            ->whereNotNull('message_id')
            ->whereNotNull('created_at')
            ->whereRaw('TIMESTAMPDIFF(MINUTE, sent_at, created_at) BETWEEN 59 AND 61')
            ->update(['sent_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        // Nothing to undo: the ON UPDATE clause was never intended.
    }
};
