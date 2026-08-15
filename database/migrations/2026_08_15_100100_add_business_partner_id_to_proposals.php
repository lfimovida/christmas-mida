<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Liga um processo de crédito (proposals com business_sector_id = 2) ao
 * Parceiro(a) de Negócio — um CONTACTO reutilizável (business_partners), não um
 * utilizador (decisão da reunião de 13/08). NULL = processo sem parceiro.
 *
 * Substitui a versão anterior desta migração (branch PR #148, nunca em main)
 * em que a FK apontava para users. Em ambientes que chegaram a correr essa
 * versão, a coluna já existe a apontar para users com ids de utilizadores —
 * valores sem sentido na nova tabela — por isso: limpa os valores, larga a FK
 * antiga e volta a criá-la contra business_partners. Idempotente em ambos os
 * cenários (coluna inexistente / coluna já repontada).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('proposals', 'business_partner_id')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->foreignId('business_partner_id')
                    ->nullable()
                    ->after('credit_manager_id')
                    ->constrained('business_partners')
                    ->nullOnDelete();
            });

            return;
        }

        // Coluna já existe (ambiente que correu a versão v1 do PR #148, com a
        // FK -> users): os valores eram ids de utilizadores — inválidos como
        // contactos — limpa-os antes de repontar a FK.
        DB::table('proposals')->whereNotNull('business_partner_id')->update(['business_partner_id' => null]);

        // Larga a FK antiga (nome convencional do Laravel). try/catch em vez de
        // introspecção: se já não existir (migração re-corrida), segue em frente.
        try {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropForeign(['business_partner_id']);
            });
        } catch (\Throwable $e) {
            Log::info('business_partner_id: no users FK to drop (' . $e->getMessage() . ')');
        }

        try {
            Schema::table('proposals', function (Blueprint $table) {
                $table->foreign('business_partner_id')
                    ->references('id')->on('business_partners')
                    ->nullOnDelete();
            });
        } catch (\Throwable $e) {
            // FK já aponta para business_partners (re-execução) — nada a fazer.
            Log::info('business_partner_id: FK to business_partners already present (' . $e->getMessage() . ')');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proposals', 'business_partner_id')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropConstrainedForeignId('business_partner_id');
            });
        }
    }
};
