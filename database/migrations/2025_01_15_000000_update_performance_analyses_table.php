<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // On a fresh install the create migration (2025_02_24) already includes these
        // columns, so this update migration is a no-op in that scenario.
        if (!Schema::hasTable('performance_analyses') || !Schema::hasColumn('performance_analyses', 'created_date')) {
            return;
        }

        Schema::table('performance_analyses', function (Blueprint $table) {
            // Add missing fields
            $table->text('challenges')->nullable()->after('rgpds');
            $table->text('improvements')->nullable()->after('challenges');
            
            // Add year and month columns for better querying
            $table->integer('year')->after('user_id');
            $table->integer('month')->after('year');
            
            // Remove the old created_date column
            $table->dropColumn('created_date');
            
            // Add proper timestamps
            $table->timestamps();
        });
        
        // Add unique constraint to prevent duplicate submissions per month
        Schema::table('performance_analyses', function (Blueprint $table) {
            $table->unique(['user_id', 'year', 'month'], 'unique_user_month_year');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('performance_analyses', function (Blueprint $table) {
            $table->dropUnique('unique_user_month_year');
            $table->dropTimestamps();
            $table->date('created_date')->after('user_id');
            $table->dropColumn(['challenges', 'improvements', 'year', 'month']);
        });
    }
};
