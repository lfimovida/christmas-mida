<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * Set default priority and stage for existing funding proposals.
     * Since we're replacing status with stage, all existing proposals
     * start at "Novo" stage and can be moved through workflow by CreditManager.
     */
    public function up(): void
    {
        // Set default priority to 'media' and stage to 'Novo' for all existing funding proposals
        // Only update proposals where these fields are NULL (in case migration is run multiple times)
        DB::table('proposals')
            ->where('business_sector_id', 2) // Only funding proposals
            ->whereNull('priority')
            ->update([
                'priority' => 'media',
                'stage' => 'Novo'
            ]);
    }

    /**
     * Reverse the migrations.
     * 
     * Note: We don't reset to NULL because the down() method of the field migration
     * will drop the columns entirely.
     */
    public function down(): void
    {
        // No action needed - columns will be dropped by the field migration
    }
};
