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
        // Ensure news_categories table exists first
        if (!Schema::hasTable('news_categories')) {
            throw new \Exception('news_categories table must exist before running this migration. Please run the create_news_categories_table migration first.');
        }

        Schema::table('news', function (Blueprint $table) {
            $table->text('content')->nullable()->after('title');
            $table->text('excerpt')->nullable()->after('content');
            $table->string('image_url')->nullable()->after('excerpt');
            $table->boolean('published')->default(false)->after('image_url');
            $table->boolean('is_public')->default(false)->after('published');
            $table->timestamp('published_at')->nullable()->after('is_public');
            
            // Add author_id column first, then foreign key
            $table->unsignedBigInteger('author_id')->nullable()->after('published_at');
            
            // Add category_id column first, then foreign key
            $table->unsignedBigInteger('category_id')->nullable()->after('author_id');
            
            $table->string('slug')->unique()->nullable()->after('category_id');
            $table->dropColumn('url'); // Remove old url column
        });

        // Ensure tables use InnoDB engine (required for foreign keys)
        // MyISAM doesn't support foreign keys, which is common on some cPanel configurations
        $databaseName = DB::getDatabaseName();
        try {
            $newsEngine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'news'",
                [$databaseName]
            );
            $categoriesEngine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'news_categories'",
                [$databaseName]
            );
            
            // Convert to InnoDB if using MyISAM
            if ($newsEngine && $newsEngine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `news` ENGINE=InnoDB');
            }
            if ($categoriesEngine && $categoriesEngine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `news_categories` ENGINE=InnoDB');
            }
        } catch (\Exception $e) {
            // If we can't check/fix engine, continue and let the foreign key creation attempt fail with a clear error
        }

        // Add foreign keys separately using raw SQL to avoid charset issues
        // This ensures compatibility with cPanel MySQL configurations
        try {
            DB::statement('ALTER TABLE `news` ADD CONSTRAINT `news_author_id_foreign` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE SET NULL');
        } catch (\Exception $e) {
            // If foreign key already exists, skip
            if (strpos($e->getMessage(), 'Duplicate foreign key') === false && 
                strpos($e->getMessage(), 'already exists') === false) {
                throw $e;
            }
        }

        try {
            DB::statement('ALTER TABLE `news` ADD CONSTRAINT `news_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `news_categories` (`id`) ON DELETE SET NULL');
        } catch (\Exception $e) {
            // If foreign key already exists, skip
            if (strpos($e->getMessage(), 'Duplicate foreign key') === false && 
                strpos($e->getMessage(), 'already exists') === false) {
                // Provide helpful error message for charset/engine issues
                if (strpos($e->getMessage(), 'errno: 150') !== false) {
                    throw new \Exception(
                        'Foreign key constraint failed (errno: 150). Common causes: ' .
                        '1) Tables must use InnoDB engine (not MyISAM), ' .
                        '2) Referenced table/column must exist, ' .
                        '3) Data types must match exactly. ' .
                        'Original error: ' . $e->getMessage()
                    );
                }
                throw $e;
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            // Drop foreign keys first (using constraint names)
            $table->dropForeign('news_author_id_foreign');
            $table->dropForeign('news_category_id_foreign');
            
            // Then drop columns
            $table->dropColumn([
                'content',
                'excerpt',
                'image_url',
                'published',
                'is_public',
                'published_at',
                'author_id',
                'category_id',
                'slug'
            ]);
            $table->string('url')->nullable();
        });
    }
};
