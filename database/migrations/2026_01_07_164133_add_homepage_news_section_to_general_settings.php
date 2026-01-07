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
        // Insert homepage newsletter section settings (empty values - to be filled via backoffice)
        DB::table('general_settings')->insert([
            [
                'key' => 'homepage_news_tags',
                'value' => '',
                'type' => 'string',
                'description' => 'Tags exibidas na secção de newsletter da página inicial (ex: #jornal #noticias)',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_news_title',
                'value' => '',
                'type' => 'string',
                'description' => 'Título da secção de newsletter na página inicial',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_news_description',
                'value' => '',
                'type' => 'text',
                'description' => 'Texto descritivo da secção de newsletter na página inicial',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_news_button_text',
                'value' => '',
                'type' => 'string',
                'description' => 'Texto do botão na secção de newsletter',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_news_button_pdf',
                'value' => '',
                'type' => 'string',
                'description' => 'PDF para download no botão da secção de newsletter (máx. 2MB)',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_news_image',
                'value' => '',
                'type' => 'string',
                'description' => 'Imagem para a secção de newsletter (máx. 2MB)',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('general_settings')
            ->whereIn('key', [
                'homepage_news_tags',
                'homepage_news_title',
                'homepage_news_description',
                'homepage_news_button_text',
                'homepage_news_button_pdf',
                'homepage_news_image',
            ])
            ->delete();
    }
};
