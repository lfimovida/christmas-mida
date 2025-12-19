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
        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['academy_specific']);
            $table->dropIndex(['category']);
            $table->dropIndex(['candidate_id']);
            $table->dropIndex(['trainee_id']);
            $table->dropForeign(['candidate_id']);
            $table->dropForeign(['trainee_id']);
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
