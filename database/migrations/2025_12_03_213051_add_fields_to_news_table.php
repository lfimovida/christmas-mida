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
        Schema::table('news', function (Blueprint $table) {
            $table->text('content')->nullable()->after('title');
            $table->text('excerpt')->nullable()->after('content');
            $table->string('image_url')->nullable()->after('excerpt');
            $table->boolean('published')->default(false)->after('image_url');
            $table->boolean('is_public')->default(false)->after('published');
            $table->timestamp('published_at')->nullable()->after('is_public');
            $table->foreignId('author_id')->nullable()->constrained('users')->onDelete('set null')->after('published_at');
            $table->foreignId('category_id')->nullable()->constrained('news_categories')->onDelete('set null')->after('author_id');
            $table->string('slug')->unique()->nullable()->after('category_id');
            $table->dropColumn('url'); // Remove old url column
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('news', function (Blueprint $table) {
            $table->dropForeign(['author_id']);
            $table->dropForeign(['category_id']);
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
