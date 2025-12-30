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
        // Insert homepage simulate URL settings
        DB::table('general_settings')->insert([
            [
                'key' => 'homepage_simulate_url_normal',
                'value' => 'simulate',
                'type' => 'string',
                'description' => 'URL ou nome da rota para redirecionar quando o botão "Simular" é clicado na página inicial (modo normal). Pode ser um nome de rota (ex: "simulate") ou uma URL externa.',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'homepage_simulate_url_god',
                'value' => 'simulate',
                'type' => 'string',
                'description' => 'URL ou nome da rota para redirecionar quando o botão "Simular" é clicado na página inicial (modo god). Pode ser um nome de rota (ex: "simulate") ou uma URL externa.',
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
            ->whereIn('key', ['homepage_simulate_url_normal', 'homepage_simulate_url_god'])
            ->delete();
    }
};
