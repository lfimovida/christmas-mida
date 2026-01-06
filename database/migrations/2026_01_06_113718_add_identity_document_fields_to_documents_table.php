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
        Schema::table('documents', function (Blueprint $table) {
            // Add identity document type column
            $table->string('identity_document_type')->nullable()->after('document_type'); // 'cc', 'passport', 'titulo_residencia', 'other'
            
            // Add generic document side column (replaces cc_side for non-CC documents)
            $table->string('document_side')->nullable()->after('cc_side'); // 'front', 'back', 'single'
            
            // Make cc_side nullable for backward compatibility
            // (It's already nullable, but we ensure it stays that way)
        });

        // Migrate existing CC documents
        DB::table('documents')
            ->where('document_type', 'cc')
            ->whereNull('identity_document_type')
            ->update([
                'identity_document_type' => 'cc',
                'document_side' => DB::raw('cc_side')
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn([
                'identity_document_type',
                'document_side'
            ]);
        });
    }
};
