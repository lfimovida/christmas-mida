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

        // Larga a FK antiga (nome convencional do Laravel). Só engolimos o caso
        // esperado — a FK já não existir (migração re-corrida) — para uma falha
        // genuína (ex.: sem permissões, tabela em falta) não passar despercebida.
        try {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropForeign(['business_partner_id']);
            });
        } catch (\Throwable $e) {
            if (! $this->isMissingKeyError($e)) {
                throw $e;
            }
            Log::info('business_partner_id: no FK to drop (' . $e->getMessage() . ')');
        }

        // Recria a FK contra business_partners. Só engolimos o caso idempotente
        // (a FK já aponta para business_partners); qualquer outra falha é grave —
        // deixaria a coluna sem FK — por isso regista-se como erro e re-lança-se,
        // para não passar por uma migração "meio-feita" silenciosa.
        try {
            Schema::table('proposals', function (Blueprint $table) {
                $table->foreign('business_partner_id')
                    ->references('id')->on('business_partners')
                    ->nullOnDelete();
            });
        } catch (\Throwable $e) {
            if ($this->isDuplicateKeyError($e)) {
                Log::info('business_partner_id: FK to business_partners already present (' . $e->getMessage() . ')');

                return;
            }
            Log::error('business_partner_id: failed to (re)create FK to business_partners (' . $e->getMessage() . ')');
            throw $e;
        }
    }

    /**
     * A FK/índice a largar não existe? (drop idempotente). MySQL/MariaDB: errno
     * 1091 ("Can't DROP ...; check that column/key exists") / 1025; SQLite/outros:
     * mensagem "no such"/"doesn't exist". Restrito para não engolir falhas reais.
     */
    private function isMissingKeyError(\Throwable $e): bool
    {
        $errno = $e->errorInfo[1] ?? null;
        if (in_array($errno, [1091, 1025], true)) {
            return true;
        }
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'check that column/key exists')
            || str_contains($msg, "doesn't exist")
            || str_contains($msg, 'does not exist')
            || str_contains($msg, 'no such');
    }

    /**
     * A FK já existe? (re-add idempotente). MySQL/MariaDB: errno 1826 (nome de FK
     * duplicado) / 1005 (errno 121). Restrito para não engolir falhas reais.
     */
    private function isDuplicateKeyError(\Throwable $e): bool
    {
        $errno = $e->errorInfo[1] ?? null;
        if (in_array($errno, [1826, 1005], true)) {
            return true;
        }
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'duplicate foreign key')
            || str_contains($msg, 'already exists')
            || str_contains($msg, 'errno: 121');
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
