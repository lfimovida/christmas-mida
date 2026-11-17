<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Publication and human replies serialize on the ticket row. Legacy MyISAM
        // cannot provide this guarantee. Preserve all rows; no new foreign keys.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (['support_tickets', 'support_ticket_comments'] as $name) {
                $engine = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                    [DB::getDatabaseName(), $name])->engine;
                if (strcasecmp($engine, 'InnoDB') !== 0) {
                    DB::statement("ALTER TABLE `{$name}` ENGINE = InnoDB");
                }
            }
        }
        Schema::table('support_tickets', fn (Blueprint $table) => $table->json('mida_automation')->nullable());
        Schema::table('support_ticket_comments', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->string('mida_key', 64)->nullable()->unique();
            $table->json('mida_provenance')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('support_ticket_comments')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Rollback refused: preserve existing system comments and their provenance.');
        }
        Schema::table('support_ticket_comments', function (Blueprint $table) {
            $table->dropUnique(['mida_key']);
            $table->dropColumn(['mida_key', 'mida_provenance']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
        Schema::table('support_tickets', fn (Blueprint $table) => $table->dropColumn('mida_automation'));
        // Do not restore a non-transactional engine after enabling audited replies.
    }
};
