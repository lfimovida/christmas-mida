<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * This migration is idempotent - it checks if columns exist before adding them.
     * This ensures it works whether the original migration (2025_12_17_164526) 
     * ran successfully or not. Safe to run even if columns already exist.
     */
    public function up(): void
    {
        // Add category column if it doesn't exist
        if (!Schema::hasColumn('documents', 'category')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->string('category')->nullable()->after('document_type');
            });
        }

        // Add academy_specific column if it doesn't exist
        if (!Schema::hasColumn('documents', 'academy_specific')) {
            Schema::table('documents', function (Blueprint $table) {
                // Try after category, but if it doesn't exist, after document_type
                $afterColumn = Schema::hasColumn('documents', 'category') ? 'category' : 'document_type';
                $table->boolean('academy_specific')->default(false)->after($afterColumn);
            });
        }

        // Add assigned_role column if it doesn't exist
        if (!Schema::hasColumn('documents', 'assigned_role')) {
            Schema::table('documents', function (Blueprint $table) {
                $afterColumn = Schema::hasColumn('documents', 'academy_specific') ? 'academy_specific' : (Schema::hasColumn('documents', 'category') ? 'category' : 'document_type');
                $table->string('assigned_role')->nullable()->after($afterColumn);
            });
        }

        // Add candidate_id column if it doesn't exist
        if (!Schema::hasColumn('documents', 'candidate_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $afterColumn = Schema::hasColumn('documents', 'assigned_role') ? 'assigned_role' : (Schema::hasColumn('documents', 'academy_specific') ? 'academy_specific' : 'document_type');
                $table->foreignId('candidate_id')->nullable()->after($afterColumn)->constrained('academy_candidates')->onDelete('cascade');
            });
        }

        // Add trainee_id column if it doesn't exist
        if (!Schema::hasColumn('documents', 'trainee_id')) {
            Schema::table('documents', function (Blueprint $table) {
                $afterColumn = Schema::hasColumn('documents', 'candidate_id') ? 'candidate_id' : (Schema::hasColumn('documents', 'assigned_role') ? 'assigned_role' : 'document_type');
                $table->foreignId('trainee_id')->nullable()->after($afterColumn)->constrained('academy_trainees')->onDelete('cascade');
            });
        }

        // Add indexes if columns exist (wrap in try-catch as they might already exist)
        $columnsToIndex = ['academy_specific', 'category', 'candidate_id', 'trainee_id'];
        foreach ($columnsToIndex as $column) {
            if (Schema::hasColumn('documents', $column)) {
                try {
                    Schema::table('documents', function (Blueprint $table) use ($column) {
                        $table->index($column);
                    });
                } catch (\Exception $e) {
                    // Index might already exist, ignore
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     * Only drops columns if they exist.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            if (Schema::hasColumn('documents', 'trainee_id')) {
                try {
                    $table->dropForeign(['trainee_id']);
                } catch (\Exception $e) {
                    // Ignore if already dropped
                }
                try {
                    $table->dropIndex(['trainee_id']);
                } catch (\Exception $e) {
                    // Ignore if already dropped
                }
                $table->dropColumn('trainee_id');
            }

            if (Schema::hasColumn('documents', 'candidate_id')) {
                try {
                    $table->dropForeign(['candidate_id']);
                } catch (\Exception $e) {
                    // Ignore if already dropped
                }
                try {
                    $table->dropIndex(['candidate_id']);
                } catch (\Exception $e) {
                    // Ignore if already dropped
                }
                $table->dropColumn('candidate_id');
            }

            if (Schema::hasColumn('documents', 'assigned_role')) {
                $table->dropColumn('assigned_role');
            }

            if (Schema::hasColumn('documents', 'academy_specific')) {
                try {
                    $table->dropIndex(['academy_specific']);
                } catch (\Exception $e) {
                    // Ignore if already dropped
                }
                $table->dropColumn('academy_specific');
            }

            if (Schema::hasColumn('documents', 'category')) {
                try {
                    $table->dropIndex(['category']);
                } catch (\Exception $e) {
                    // Ignore if already dropped
                }
                $table->dropColumn('category');
            }
        });
    }
};
