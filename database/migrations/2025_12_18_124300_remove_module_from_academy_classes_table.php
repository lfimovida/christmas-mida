<?php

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
        Schema::table('academy_classes', function (Blueprint $table) {
            // Check if column exists before trying to drop
            if (Schema::hasColumn('academy_classes', 'module_id')) {
                // Try to drop foreign key if it exists (handle different naming conventions)
                $foreignKeys = $this->getForeignKeys('academy_classes');
                foreach ($foreignKeys as $key) {
                    if (str_contains($key, 'module_id')) {
                        $table->dropForeign($key);
                        break;
                    }
                }
                $table->dropColumn('module_id');
            }
        });
    }

    /**
     * Get foreign key names for a table
     */
    private function getForeignKeys(string $table): array
    {
        $database = config('database.connections.mysql.database');
        $keys = DB::select("
            SELECT CONSTRAINT_NAME 
            FROM information_schema.KEY_COLUMN_USAGE 
            WHERE TABLE_SCHEMA = ? 
            AND TABLE_NAME = ? 
            AND REFERENCED_TABLE_NAME IS NOT NULL
        ", [$database, $table]);
        
        return array_map(fn($key) => $key->CONSTRAINT_NAME, $keys);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('academy_classes', function (Blueprint $table) {
            if (!Schema::hasColumn('academy_classes', 'module_id')) {
                $table->foreignId('module_id')->nullable()->after('nome')->constrained('academy_modules')->onDelete('cascade');
            }
        });
    }
};
