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
        // Insert default euribor setting
        DB::table('general_settings')->insert([
            [
                'key' => 'vh_default_euribor',
                'value' => '2.217',
                'type' => 'string',
                'description' => 'Valor padrão da taxa Euribor para o simulador de Vida Habitação',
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
        DB::table('general_settings')->where('key', 'vh_default_euribor')->delete();
    }
};
