<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100440 — apagar uma inscrição já não pode levar as tentativas de teste atrás.
 *
 * A app deixou de apagar a inscrição ao remover um formando da turma (passa a
 * «dropped»), mas onde a FK academy_quiz_attempts.enrollment_id existe com
 * ON DELETE CASCADE (testes, instalações novas) qualquer delete da inscrição
 * (ex.: a limpeza de um avanço automático, LF-261) continuaria a apagar
 * tentativas e respostas. Passa a ON DELETE SET NULL: a tentativa fica, sem
 * turma. A coluna já é nullable (2026_02_10_200000), por isso SET NULL é válido.
 *
 * Só mexe onde a FK existe. Em produção não há FK (medido no backup de 20/10)
 * e em tabelas MyISAM as FK não existem: nesses casos é um no-op, no up e no down.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceRule('CASCADE', 'SET NULL');
    }

    public function down(): void
    {
        $this->replaceRule('SET NULL', 'CASCADE');
    }

    private function replaceRule(string $from, string $to): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) || ! Schema::hasTable('academy_quiz_attempts')) {
            return;
        }

        $fk = DB::selectOne(
            'SELECT rc.CONSTRAINT_NAME AS name, rc.DELETE_RULE AS delete_rule
               FROM information_schema.REFERENTIAL_CONSTRAINTS rc
               JOIN information_schema.KEY_COLUMN_USAGE kcu
                 ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA
                AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME
                AND kcu.TABLE_NAME = rc.TABLE_NAME
              WHERE rc.CONSTRAINT_SCHEMA = DATABASE()
                AND rc.TABLE_NAME = ?
                AND rc.REFERENCED_TABLE_NAME = ?
                AND kcu.COLUMN_NAME = ?',
            ['academy_quiz_attempts', 'academy_class_enrollments', 'enrollment_id']
        );

        // Sem FK (produção, MyISAM) ou já noutra regra: nada a fazer.
        if (! $fk || strtoupper($fk->delete_rule) !== $from) {
            return;
        }

        // SET NULL exige coluna nullable; se alguém a tornou NOT NULL, não mexer.
        if ($to === 'SET NULL') {
            $col = DB::selectOne(
                'SELECT IS_NULLABLE AS n FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                ['academy_quiz_attempts', 'enrollment_id']
            );
            if (! $col || strtoupper($col->n) !== 'YES') {
                return;
            }
        }

        DB::statement('ALTER TABLE `academy_quiz_attempts` DROP FOREIGN KEY `'.$fk->name.'`');
        DB::statement(
            'ALTER TABLE `academy_quiz_attempts` ADD CONSTRAINT `'.$fk->name.'`
             FOREIGN KEY (`enrollment_id`) REFERENCES `academy_class_enrollments` (`id`)
             ON DELETE '.$to
        );
    }
};
