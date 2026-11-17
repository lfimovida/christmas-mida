<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('general_settings', 'vh_euribor_revision')) {
            Schema::table('general_settings', function (Blueprint $table) {
                $table->unsignedBigInteger('vh_euribor_revision')->default(0);
            });
        }
        if (! Schema::hasColumn('dynamic_setting_change_proposals', 'current_revision')) {
            Schema::table('dynamic_setting_change_proposals', function (Blueprint $table) {
                $table->unsignedBigInteger('current_revision')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Never erase a used revision: reinstallation could reuse an old token.
        $used = Schema::hasColumn('general_settings', 'vh_euribor_revision')
            && DB::table('general_settings')->where('vh_euribor_revision', '>', 0)->exists();
        $captured = Schema::hasColumn('dynamic_setting_change_proposals', 'current_revision')
            && DB::table('dynamic_setting_change_proposals')->whereNotNull('current_revision')->exists();
        if ($used || $captured) {
            throw new RuntimeException('VH revisions are in use; retain the revision columns during code rollback.');
        }
        if (Schema::hasColumn('dynamic_setting_change_proposals', 'current_revision')) {
            Schema::table('dynamic_setting_change_proposals', fn (Blueprint $table) => $table->dropColumn('current_revision'));
        }
        if (Schema::hasColumn('general_settings', 'vh_euribor_revision')) {
            Schema::table('general_settings', fn (Blueprint $table) => $table->dropColumn('vh_euribor_revision'));
        }
    }
};
