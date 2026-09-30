<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100433 — índice (year, month) em `commissions`.
 *
 * `CommissionToDBConverter::saveToDatabase` tranca as linhas do mês com
 * `FOR UPDATE` (LF-100421). Sem índice nessas colunas o InnoDB percorre a
 * tabela toda e, em REPEATABLE READ, tranca TODAS as linhas: durante cada
 * gravação de uma geração, marcar como pago, carregar um recibo ou
 * desmarcar o pago de QUALQUER mês ficava à espera. Com o índice, o lock
 * fica nas linhas do mês gerado.
 *
 * Só um índice, sem FK: não há armadilha MyISAM. Em InnoDB vai com
 * ALGORITHM=INPLACE, LOCK=NONE (a tabela continua a aceitar escritas
 * enquanto o índice se constrói); noutro engine, ALTER normal.
 */
return new class extends Migration
{
    private const INDEX = 'commissions_year_month_index';

    public function up(): void
    {
        if (Schema::hasIndex('commissions', self::INDEX)) {
            return;
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) && $this->engine() === 'innodb') {
            DB::statement('ALTER TABLE `commissions` ADD INDEX `' . self::INDEX . '` (`year`, `month`), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table('commissions', fn (Blueprint $table) => $table->index(['year', 'month'], self::INDEX));
    }

    public function down(): void
    {
        if (Schema::hasIndex('commissions', self::INDEX)) {
            Schema::table('commissions', fn (Blueprint $table) => $table->dropIndex(self::INDEX));
        }
    }

    private function engine(): string
    {
        $row = DB::selectOne(
            'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [DB::getDatabaseName(), 'commissions'],
        );

        return strtolower((string) ($row->engine ?? ''));
    }
};
