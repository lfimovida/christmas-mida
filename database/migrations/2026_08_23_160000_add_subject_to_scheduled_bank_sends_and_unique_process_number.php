<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Duas coisas que o token `[LF-n]` transforma de cosméticas em estruturais.
 *
 *  - `proposals.number` passa a ser único. Enquanto era só o número que se
 *    dizia ao telefone, dois processos com o mesmo número eram um incómodo;
 *    agora é a chave que liga a resposta de um banco a um processo, e um
 *    número repetido resolve para dois processos — a FINE vai parar ao ficheiro
 *    errado, sem ninguém dar por isso. O índice é também o que o futuro poller
 *    vai usar para procurar.
 *  - `scheduled_bank_sends.subject` passa a existir. A GC podia escrever um
 *    assunto num email personalizado agendado e o assunto era descartado em
 *    silêncio: a coluna não existia, a validação não o mencionava, e o envio
 *    saía horas depois com o assunto genérico.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('scheduled_bank_sends') && !Schema::hasColumn('scheduled_bank_sends', 'subject')) {
            Schema::table('scheduled_bank_sends', function (Blueprint $table) {
                $table->string('subject')->nullable()->after('note');
            });
        }

        $this->makeProcessNumberUnique();
    }

    /**
     * The index is only created when the data can take it.
     *
     * A deploy that dies here would be worse than the duplicate it is trying to
     * prevent: LF production runs migrations by hand, on a live system. So when
     * duplicates exist the migration says so, loudly and with the numbers in
     * the message, and leaves the table alone for a human to reconcile — a
     * process number that has already been quoted to a bank is not something a
     * migration should be renumbering on its own.
     */
    private function makeProcessNumberUnique(): void
    {
        if (!Schema::hasTable('proposals') || !Schema::hasColumn('proposals', 'number')) {
            return;
        }

        foreach (Schema::getIndexes('proposals') as $index) {
            if (($index['columns'] ?? []) === ['number'] && ($index['unique'] ?? false)) {
                return; // already there
            }
        }

        // An empty string is not a number, and the app already treats it as
        // absent (generateNumber() skips it; BankEmailCorrelation falls back to
        // "P{id}"). MySQL, however, counts '' as a value: two blank rows violate
        // the unique index. Normalising them to NULL — which the index allows
        // any number of — costs nothing semantically and removes a whole class
        // of "index could not be created" that named none of the offending rows.
        DB::table('proposals')->where('number', '')->update(['number' => null]);

        $duplicates = DB::table('proposals')
            ->select('number', DB::raw('COUNT(*) as total'))
            ->whereNotNull('number')
            ->groupBy('number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('total', 'number');

        if ($duplicates->isNotEmpty()) {
            // Deliberately not fatal: LF production runs migrations by hand on a
            // live system, and the entrypoint migrates on every boot, so a throw
            // here is a crash loop. But a skipped index used to be invisible
            // afterwards — this migration was recorded as done and no later boot
            // ever retried it. `bancos:indice-numero-processo` is the retry, and
            // it runs daily, so the index appears by itself the day a human
            // reconciles the duplicates named below.
            Log::error(
                'proposals.number tem duplicados — índice único NÃO criado. '
                . 'Enquanto existirem, o token [LF-n] de um email a um banco resolve para mais do que um processo. '
                . 'Corre `php artisan bancos:indice-numero-processo` depois de os reconciliar. '
                . 'Números repetidos: ' . $duplicates->keys()->implode(', ')
            );

            return;
        }

        try {
            Schema::table('proposals', function (Blueprint $table) {
                $table->unique('number');
            });
        } catch (\Throwable $e) {
            // A concurrent insert can still lose the race between the check and
            // the index. Report it; do not take the deploy down with it.
            Log::error('Não foi possível criar o índice único em proposals.number: ' . $e->getMessage());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('proposals') && Schema::hasColumn('proposals', 'number')) {
            try {
                Schema::table('proposals', function (Blueprint $table) {
                    $table->dropUnique(['number']);
                });
            } catch (\Throwable $e) {
                // Never existed; nothing to undo.
            }
        }

        if (Schema::hasTable('scheduled_bank_sends') && Schema::hasColumn('scheduled_bank_sends', 'subject')) {
            Schema::table('scheduled_bank_sends', function (Blueprint $table) {
                $table->dropColumn('subject');
            });
        }
    }
};
