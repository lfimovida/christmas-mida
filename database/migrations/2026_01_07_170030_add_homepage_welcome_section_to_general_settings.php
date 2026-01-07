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
        // Insert homepage welcome section settings (empty values - to be filled via backoffice)
        DB::table('general_settings')->insert([
            [
                'key' => 'homepage_welcome_tags',
                'value' => '',
                'type' => 'string',
                'description' => 'Tags exibidas na secção de boas-vindas da página inicial (ex: #seguros #financiamentos #imobiliaria)',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_welcome_title',
                'value' => '',
                'type' => 'string',
                'description' => 'Título da secção de boas-vindas na página inicial',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_welcome_description',
                'value' => '',
                'type' => 'text',
                'description' => 'Texto descritivo da secção de boas-vindas na página inicial',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_welcome_image',
                'value' => '',
                'type' => 'string',
                'description' => 'Imagem para a secção de boas-vindas (máx. 2MB)',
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
                'homepage_welcome_tags',
                'homepage_welcome_title',
                'homepage_welcome_description',
                'homepage_welcome_image',
            ])
            ->delete();
    }
};
