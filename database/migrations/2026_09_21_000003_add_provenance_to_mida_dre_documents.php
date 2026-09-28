<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mida_dre_documents', function (Blueprint $table) {
            $table->string('publication_channel', 16)->default('DRE')->after('source_key');
            $table->string('series', 4)->nullable()->after('publication_channel');
            $table->string('part', 4)->nullable()->after('series');
            $table->string('document_type')->nullable()->after('part');
            $table->string('official_identifier')->nullable()->after('document_type');
            $table->string('origin_institution')->nullable()->after('official_identifier');
            $table->json('relevance_categories')->nullable()->after('origin_institution');

            $table->index(['series', 'part', 'published_at'], 'mida_dre_series_part_date_index');
            $table->index('origin_institution', 'mida_dre_origin_institution_index');
        });
    }

    public function down(): void
    {
        Schema::table('mida_dre_documents', function (Blueprint $table) {
            $table->dropIndex('mida_dre_series_part_date_index');
            $table->dropIndex('mida_dre_origin_institution_index');
            $table->dropColumn([
                'publication_channel',
                'series',
                'part',
                'document_type',
                'official_identifier',
                'origin_institution',
                'relevance_categories',
            ]);
        });
    }
};
