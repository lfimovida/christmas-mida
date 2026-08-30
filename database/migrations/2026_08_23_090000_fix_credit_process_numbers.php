<?php

use App\Models\Proposal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * LF-349 "Corrigir números dos processos de crédito".
 *
 * The 2026-08-10 rewrite changed how numbers are minted but never touched the
 * rows that already existed, so production was left with three problems at once:
 *
 *  1. 34 credit processes with no number at all — including live ones sitting in
 *     "Simulação de Bancos Enviada" and "Escrituras Agendada". The detail header
 *     falls back to the row id when the number is missing, so each of those
 *     shows a database id dressed up as an official reference.
 *  2. Empty-string numbers, which every query has to special-case ('' is not
 *     NULL) and which would block the unique index below.
 *  3. Nothing stopping two processes from sharing a number: the generator reads
 *     the max and adds one without a lock, and the column had no unique index.
 *     A collision is silent and then permanent — both rows report the same max,
 *     so the sequence stops advancing.
 *
 * Legacy LFS.mm.nnn numbers are deliberately NOT migrated into the new sequence:
 * they have been quoted to clients in emails, documents and bank correspondence
 * for over a year, and renumbering them would break every one of those
 * references. Only the gaps are filled.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. '' is not a number. Normalise before anything counts or indexes it.
        $blanked = DB::table('proposals')->where('number', '')->update(['number' => null]);

        // 2. Any pre-existing duplicate has to go before the unique index, or the
        //    index creation fails. Bare-sequence duplicates are resolved here (the
        //    oldest row keeps the number); a duplicated LEGACY number aborts the
        //    migration instead — see resolveDuplicates().
        $renumbered = $this->resolveDuplicates();

        // 3. Fill in the missing numbers, oldest process first.
        $assigned = Proposal::backfillMissingNumbers();

        // 4. Now the column can carry the constraint that makes a future
        //    collision impossible instead of silent.
        //
        //    Adding an index is DDL, so it is not covered by the transaction the
        //    steps above run in: a crash between phases leaves the index created
        //    but the migration unrecorded, and the retry would die with
        //    "1061 Duplicate key name". Checking first makes the re-run a no-op.
        if (!$this->uniqueIndexExists()) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->unique('number', 'proposals_number_unique');
            });
        }

        Log::info('LF-349 process numbering fix', [
            'blanked_to_null'   => $blanked,
            'duplicates_fixed'  => count($renumbered),
            'numbers_backfilled' => count($assigned),
        ]);
    }

    public function down(): void
    {
        // Only the constraint is reversible. The numbers themselves stay: they
        // are handed to clients as the reference for their process, so taking
        // them back would be the destructive direction, not the safe one.
        if ($this->uniqueIndexExists()) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropUnique('proposals_number_unique');
            });
        }
    }

    private function uniqueIndexExists(): bool
    {
        // Schema::hasIndex, not an information_schema query: MariaDB materialises
        // information_schema.statistics for every table in every schema before
        // applying the WHERE, which is slow enough to look like a hang.
        return Schema::hasIndex('proposals', 'proposals_number_unique');
    }

    /**
     * Resolve duplicates so the unique index can be created.
     *
     * A LEGACY duplicate stops the deploy instead of being fixed automatically.
     * The reasoning is specific to what production actually holds: exactly one
     * process carries a bare 5xxx number, so any duplicate existing today is
     * necessarily legacy-vs-legacy. Auto-resolving it would hand the newer row a
     * bare 50xx — silently rewriting an LFS.mm.nnn that has been quoted to the
     * client, the bank and the process documents for a year, with nothing but a
     * log line as evidence. That is precisely the harm this migration is meant
     * to prevent, so it is a human decision, not a migration's.
     *
     * Bare-sequence duplicates can only come from the new scheme's known race,
     * where neither value has any history worth preserving, so those still
     * resolve automatically.
     *
     * @return array<int, array{id: int, from: string, to: string}>
     * @throws \RuntimeException when a legacy LFS number is duplicated
     */
    private function resolveDuplicates(): array
    {
        $duplicated = DB::table('proposals')
            ->select('number')
            ->whereNotNull('number')
            ->groupBy('number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('number');

        $legacy = $duplicated->filter(fn ($number) => preg_match('/^LFS\./i', (string) $number) === 1);

        if ($legacy->isNotEmpty()) {
            throw new \RuntimeException(
                'LF-349: número(s) de processo legado(s) duplicado(s) em proposals.number: '
                . $legacy->implode(', ')
                . '. A migração foi interrompida de propósito: renumerar um número LFS já comunicado ao cliente '
                . 'e ao banco tem de ser uma decisão humana. Corrija os duplicados à mão (decidindo qual processo '
                . 'mantém o número) e volte a correr a migração.'
            );
        }

        $fixed = [];

        foreach ($duplicated as $number) {
            $rows = DB::table('proposals')
                ->where('number', $number)
                ->orderBy('created_at')
                ->orderBy('id')
                ->pluck('id');

            // skip(1): the first row keeps the number.
            foreach ($rows->skip(1) as $id) {
                DB::table('proposals')->where('id', $id)->update(['number' => null]);
                $replacement = Proposal::generateNumber();
                DB::table('proposals')->where('id', $id)->update(['number' => $replacement]);

                $fixed[] = ['id' => $id, 'from' => $number, 'to' => $replacement];
            }
        }

        return $fixed;
    }
};
