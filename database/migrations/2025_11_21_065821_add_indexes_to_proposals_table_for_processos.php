<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->index('priority');
            $table->index('stage');
            $table->index('creator_id');
            $table->index(['business_sector_id', 'stage']);
            $table->index(['business_sector_id', 'priority']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // creator_id and business_sector_id are foreign keys whose only backing
        // indexes are the ones created here: on a fresh install these FKs were
        // added after the composite indexes already existed, so InnoDB reused
        // the existing composite instead of creating a dedicated FK index.
        // Recreate the single-column FK indexes first, otherwise InnoDB refuses
        // to drop the indexes that back the FKs (errno 1553). (LF-100114.)
        $indexExists = fn (string $name) => !empty(DB::select(
            "SHOW INDEX FROM `proposals` WHERE Key_name = ?", [$name]
        ));

        if (!$indexExists('proposals_creator_id_foreign')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->index('creator_id', 'proposals_creator_id_foreign');
            });
        }
        if (!$indexExists('proposals_business_sector_id_foreign')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->index('business_sector_id', 'proposals_business_sector_id_foreign');
            });
        }

        Schema::table('proposals', function (Blueprint $table) {
            $table->dropIndex(['priority']);
            $table->dropIndex(['stage']);
            $table->dropIndex(['creator_id']);
            $table->dropIndex(['business_sector_id', 'stage']);
            $table->dropIndex(['business_sector_id', 'priority']);
        });
    }
};
