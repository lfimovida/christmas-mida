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
        Schema::table('proposals', function (Blueprint $table) {
            $table->enum('priority', ['alta', 'media', 'baixa'])
                  ->default('media')
                  ->after('number');
            
            $table->string('stage')->default('Novo')->after('priority');
            
            $table->text('process_notes')->nullable()->after('stage');
            $table->timestamp('process_notes_updated_at')->nullable()->after('process_notes');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn(['priority', 'stage', 'process_notes', 'process_notes_updated_at']);
        });
    }
};
