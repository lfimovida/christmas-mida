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
        Schema::table('documents', function (Blueprint $table) {
            $table->boolean('is_public')->default(false)->after('url');
            $table->foreignId('created_by')->nullable()->constrained('users')->onDelete('set null')->after('is_public');
            $table->index('is_public');
            $table->index('created_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['created_by']);
            $table->dropIndex(['is_public']);
            $table->dropIndex(['created_by']);
            $table->dropColumn(['is_public', 'created_by']);
        });
    }
};
