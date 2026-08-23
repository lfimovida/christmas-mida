<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Ensure documents table uses InnoDB engine (required for foreign keys)
        try {
            $documentsEngine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'documents'",
                [DB::getDatabaseName()]
            );
            
            // Convert to InnoDB if using MyISAM
            if ($documentsEngine && $documentsEngine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `documents` ENGINE=InnoDB');
                Log::info('Converted documents table from MyISAM to InnoDB');
            }
        } catch (\Exception $e) {
            // If we can't check/fix engine, continue and let the foreign key creation attempt fail with a clear error
            Log::warning('Could not verify/convert documents table engine: ' . $e->getMessage());
        }

        Schema::table('documents', function (Blueprint $table) {
            // Academy-specific fields
            $table->string('category')->nullable()->after('document_type'); // Academy categories: Formações, Acompanhamento, Diverso, Campanhas Ativas, Formulários, Documento Orientador, Diplomas
            $table->boolean('academy_specific')->default(false)->after('category');
            $table->string('assigned_role')->nullable()->after('academy_specific'); // For role-based filtering: Formando, Formador, etc.
            
            // Foreign keys for academy relationships
            $table->foreignId('candidate_id')->nullable()->after('assigned_role')->constrained('academy_candidates')->onDelete('cascade');
            $table->foreignId('trainee_id')->nullable()->after('candidate_id')->constrained('academy_trainees')->onDelete('cascade');
            
            // Add indexes for performance
            $table->index('academy_specific');
            $table->index('category');
            $table->index('candidate_id');
            $table->index('trainee_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Drop the foreign keys BEFORE their backing indexes. The candidate_id /
        // trainee_id FKs are backed by the documents_candidate_id_index /
        // documents_trainee_id_index created here, so InnoDB refuses to drop
        // those indexes while the FKs exist (errno 1553). (LF-100114.)
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['candidate_id']);
            $table->dropForeign(['trainee_id']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['academy_specific']);
            $table->dropIndex(['category']);
            $table->dropIndex(['candidate_id']);
            $table->dropIndex(['trainee_id']);
            $table->dropColumn([
                'category',
                'academy_specific',
                'assigned_role',
                'candidate_id',
                'trainee_id'
            ]);
        });
    }
};
