<?php

use App\Models\Commission;
use App\Models\SalaryPayment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Ensure commission_id column exists with correct type
        if (!Schema::hasColumn('documents', 'commission_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->unsignedBigInteger('commission_id')->nullable()->after('proposal_id');
            });
        } else {
            // Column exists, ensure it's the correct type
            DB::statement('ALTER TABLE `documents` MODIFY `commission_id` BIGINT UNSIGNED NULL');
        }
        
        // Ensure salary_payment_id column exists with correct type
        if (!Schema::hasColumn('documents', 'salary_payment_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->unsignedBigInteger('salary_payment_id')->nullable()->after('commission_id');
            });
        } else {
            // Column exists, ensure it's the correct type
            DB::statement('ALTER TABLE `documents` MODIFY `salary_payment_id` BIGINT UNSIGNED NULL');
        }
        
        // Add foreign keys separately if they don't exist
        $foreignKeys = $this->getForeignKeys('documents');
        
        if (!in_array('documents_commission_id_foreign', $foreignKeys)) {
            // Check if commissions table exists
            if (Schema::hasTable('commissions')) {
                // First, ensure there are no orphaned records
                DB::statement('UPDATE `documents` SET `commission_id` = NULL WHERE `commission_id` IS NOT NULL AND `commission_id` NOT IN (SELECT `id` FROM `commissions`)');
                
                // Use raw SQL to add foreign key for better control
                try {
                    DB::statement('ALTER TABLE `documents` ADD CONSTRAINT `documents_commission_id_foreign` FOREIGN KEY (`commission_id`) REFERENCES `commissions` (`id`) ON DELETE CASCADE');
                } catch (\Exception $e) {
                    // If it fails, try without the constraint name (let MySQL generate it)
                    DB::statement('ALTER TABLE `documents` ADD FOREIGN KEY (`commission_id`) REFERENCES `commissions` (`id`) ON DELETE CASCADE');
                }
            }
        }
        
        if (!in_array('documents_salary_payment_id_foreign', $foreignKeys)) {
            // Check if salary_payments table exists
            if (Schema::hasTable('salary_payments')) {
                // Verify the referenced column exists and is the correct type
                $refColumn = DB::select("
                    SELECT COLUMN_TYPE 
                    FROM information_schema.COLUMNS 
                    WHERE TABLE_SCHEMA = ? 
                    AND TABLE_NAME = 'salary_payments' 
                    AND COLUMN_NAME = 'id'
                ", [DB::getDatabaseName()]);
                
                if (!empty($refColumn) && strpos($refColumn[0]->COLUMN_TYPE, 'bigint') !== false) {
                    // First, ensure there are no orphaned records
                    DB::statement('UPDATE `documents` SET `salary_payment_id` = NULL WHERE `salary_payment_id` IS NOT NULL AND `salary_payment_id` NOT IN (SELECT `id` FROM `salary_payments`)');
                    
                    // Use raw SQL to add foreign key for better control
                    try {
                        DB::statement('ALTER TABLE `documents` ADD CONSTRAINT `documents_salary_payment_id_foreign` FOREIGN KEY (`salary_payment_id`) REFERENCES `salary_payments` (`id`) ON DELETE CASCADE');
                    } catch (\Exception $e) {
                        // If it fails, try without the constraint name (let MySQL generate it)
                        DB::statement('ALTER TABLE `documents` ADD FOREIGN KEY (`salary_payment_id`) REFERENCES `salary_payments` (`id`) ON DELETE CASCADE');
                    }
                }
            }
        }
        
        // Add indexes if they don't exist
        $indexes = $this->getIndexes('documents');
        
        if (!in_array('documents_commission_id_index', $indexes) && Schema::hasColumn('documents', 'commission_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->index('commission_id');
            });
        }
        
        if (!in_array('documents_salary_payment_id_index', $indexes) && Schema::hasColumn('documents', 'salary_payment_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->index('salary_payment_id');
            });
        }
    }
    
    /**
     * Get all foreign key names for a table
     */
    private function getForeignKeys(string $table): array
    {
        $database = DB::getDatabaseName();
        $foreignKeys = DB::select(
            "SELECT CONSTRAINT_NAME 
             FROM information_schema.KEY_COLUMN_USAGE 
             WHERE TABLE_SCHEMA = ? 
             AND TABLE_NAME = ? 
             AND REFERENCED_TABLE_NAME IS NOT NULL",
            [$database, $table]
        );
        
        return array_map(function ($key) {
            return $key->CONSTRAINT_NAME;
        }, $foreignKeys);
    }
    
    /**
     * Get all index names for a table
     */
    private function getIndexes(string $table): array
    {
        $database = DB::getDatabaseName();
        $indexes = DB::select(
            "SELECT DISTINCT INDEX_NAME 
             FROM information_schema.STATISTICS 
             WHERE TABLE_SCHEMA = ? 
             AND TABLE_NAME = ? 
             AND INDEX_NAME != 'PRIMARY'",
            [$database, $table]
        );
        
        return array_map(function ($index) {
            return $index->INDEX_NAME;
        }, $indexes);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $foreignKeys = $this->getForeignKeys('documents');
        $indexes = $this->getIndexes('documents');
        
        Schema::table('documents', function (Blueprint $table) use ($foreignKeys, $indexes) {
            // Drop indexes if they exist
            if (in_array('documents_commission_id_index', $indexes)) {
                $table->dropIndex(['commission_id']);
            }
            if (in_array('documents_salary_payment_id_index', $indexes)) {
                $table->dropIndex(['salary_payment_id']);
            }
            
            // Drop foreign keys if they exist
            if (in_array('documents_commission_id_foreign', $foreignKeys)) {
                $table->dropForeign(['commission_id']);
            }
            if (in_array('documents_salary_payment_id_foreign', $foreignKeys)) {
                $table->dropForeign(['salary_payment_id']);
            }
            
            // Drop columns if they exist
            if (Schema::hasColumn('documents', 'commission_id')) {
                $table->dropColumn('commission_id');
            }
            if (Schema::hasColumn('documents', 'salary_payment_id')) {
                $table->dropColumn('salary_payment_id');
            }
        });
    }
};
