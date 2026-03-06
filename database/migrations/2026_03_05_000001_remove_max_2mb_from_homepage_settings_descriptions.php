<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('general_settings')
            ->where('key', 'homepage_welcome_image')
            ->update(['description' => 'Imagem para a secção de boas-vindas']);

        DB::table('general_settings')
            ->where('key', 'homepage_news_button_pdf')
            ->update(['description' => 'PDF para download no botão da secção de newsletter']);

        DB::table('general_settings')
            ->where('key', 'homepage_news_image')
            ->update(['description' => 'Imagem para a secção de newsletter']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('general_settings')
            ->where('key', 'homepage_welcome_image')
            ->update(['description' => 'Imagem para a secção de boas-vindas (máx. 2MB)']);

        DB::table('general_settings')
            ->where('key', 'homepage_news_button_pdf')
            ->update(['description' => 'PDF para download no botão da secção de newsletter (máx. 2MB)']);

        DB::table('general_settings')
            ->where('key', 'homepage_news_image')
            ->update(['description' => 'Imagem para a secção de newsletter (máx. 2MB)']);
    }
};
