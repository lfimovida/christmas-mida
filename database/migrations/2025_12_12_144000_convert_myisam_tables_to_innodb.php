<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Converts all MyISAM tables to InnoDB engine.
     * This is required for foreign key constraints to work properly.
     * 
     * This migration should run early to ensure all tables use InnoDB
     * before any foreign keys are created.
     */
    public function up(): void
    {
        $databaseName = DB::getDatabaseName();
        
        // Get all MyISAM tables in the database
        $myisamTables = DB::select(
            "SELECT TABLE_NAME 
             FROM information_schema.TABLES 
             WHERE TABLE_SCHEMA = ? 
             AND ENGINE = 'MyISAM'",
            [$databaseName]
        );
        
        if (empty($myisamTables)) {
            Log::info('No MyISAM tables found to convert.');
            return;
        }
        
        $converted = 0;
        $failed = [];
        
        foreach ($myisamTables as $table) {
            $tableName = $table->TABLE_NAME;
            
            try {
                DB::statement("ALTER TABLE `{$tableName}` ENGINE=InnoDB");
                $converted++;
                Log::info("Converted table '{$tableName}' from MyISAM to InnoDB");
            } catch (\Exception $e) {
                $failed[] = [
                    'table' => $tableName,
                    'error' => $e->getMessage()
                ];
                Log::warning("Failed to convert table '{$tableName}' to InnoDB: " . $e->getMessage());
            }
        }
        
        if (!empty($failed)) {
            $failedTables = implode(', ', array_column($failed, 'table'));
            Log::warning("Failed to convert the following tables to InnoDB: {$failedTables}");
        }
        
        Log::info("Converted {$converted} table(s) from MyISAM to InnoDB");
    }

    /**
     * Reverse the migrations.
     * Note: Converting back to MyISAM is not recommended as it will break foreign keys.
     * This method is left empty intentionally.
     */
    public function down(): void
    {
        // Intentionally left empty - converting back to MyISAM would break foreign keys
        // If you really need to rollback, you would need to drop all foreign keys first
    }
};

