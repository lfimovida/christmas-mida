<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_meetings')) {
            return;
        }
        Schema::table('mida_meetings', function (Blueprint $table) {
            if (! Schema::hasColumn('mida_meetings', 'generation')) {
                $table->uuid('generation')->nullable()->after('uuid')->index();
            }
            if (! Schema::hasColumn('mida_meetings', 'artifact_receipts')) {
                $table->json('artifact_receipts')->nullable()->after('usage');
            }
            if (! Schema::hasColumn('mida_meetings', 'data_purged_at')) {
                $table->timestamp('data_purged_at')->nullable()->after('last_callback_at')->index();
            }
            if (! Schema::hasColumn('mida_meetings', 'notification_attempts')) {
                $table->unsignedSmallInteger('notification_attempts')->default(0)->after('data_purged_at');
            }
            if (! Schema::hasColumn('mida_meetings', 'notification_last_attempt_at')) {
                $table->timestamp('notification_last_attempt_at')->nullable()->after('notification_attempts');
            }
            if (! Schema::hasColumn('mida_meetings', 'notification_sent_at')) {
                $table->timestamp('notification_sent_at')->nullable()->after('notification_last_attempt_at');
            }
            if (! Schema::hasColumn('mida_meetings', 'notification_last_error')) {
                $table->text('notification_last_error')->nullable()->after('notification_sent_at');
            }
            if (! Schema::hasColumn('mida_meetings', 'creation_requires_reconciliation')) {
                $table->boolean('creation_requires_reconciliation')->default(false)->after('notification_last_error')->index();
            }
        });
        foreach ([['mida_meetings', 'mida_meetings_requested_by_foreign'], ['mida_meeting_events', 'mida_meeting_events_meeting_id_foreign']] as [$tableName, $constraint]) {
            $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
                ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', $tableName)->where('CONSTRAINT_NAME', $constraint)->exists();
            if ($exists) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign($constraint));
            }
        }
    }

    public function down(): void {}
};
