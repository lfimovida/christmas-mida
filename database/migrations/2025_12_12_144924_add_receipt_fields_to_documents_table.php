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
        Schema::table('documents', function (Blueprint $table) {
            // Link commission receipts - only add if column doesn't exist
            if (!Schema::hasColumn('documents', 'commission_id')) {
                $table->unsignedBigInteger('commission_id')->nullable()->after('proposal_id');
            }
            
            // Link salary receipts - only add if column doesn't exist
            if (!Schema::hasColumn('documents', 'salary_payment_id')) {
                $table->unsignedBigInteger('salary_payment_id')->nullable()->after('commission_id');
            }
        });
        
        // Add foreign keys separately if they don't exist
        $foreignKeys = $this->getForeignKeys('documents');
        
        if (!in_array('documents_commission_id_foreign', $foreignKeys)) {
            Schema::table('documents', function (Blueprint $table) {
                $table->foreign('commission_id')->references('id')->on('commissions')->onDelete('cascade');
            });
        }
        
        if (!in_array('documents_salary_payment_id_foreign', $foreignKeys)) {
            Schema::table('documents', function (Blueprint $table) {
                $table->foreign('salary_payment_id')->references('id')->on('salary_payments')->onDelete('cascade');
            });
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
