<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Revisão v2 do #286 (LF-1137) — duas pessoas nunca partilham um email nem
 * um telefone. Sem índice único, duas primeiras submissões da mesma pessoa
 * em simultâneo criavam DUAS pessoas (a procura por email/telefone ainda
 * não via a outra), e a partir daí a história ficava dividida. Com o índice
 * a segunda criação falha e LeadPerson::resolveFor volta a procurar.
 *
 * Migração à parte (e não no `create` da tabela) para chegar às bases onde
 * a 2026_09_05_120000 já correu (staging). Antes de criar o índice, o que
 * já esteja duplicado (só possível por essa corrida) é fundido na pessoa
 * mais antiga — com o mesmo email ou telefone É a mesma pessoa.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['email', 'phone_normalized'] as $column) {
            $this->collapseDuplicates($column);

            if (! Schema::hasIndex('lead_people', [$column], 'unique')) {
                Schema::table('lead_people', function (Blueprint $table) use ($column) {
                    $table->unique($column);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['email', 'phone_normalized'] as $column) {
            if (Schema::hasIndex('lead_people', [$column], 'unique')) {
                Schema::table('lead_people', function (Blueprint $table) use ($column) {
                    $table->dropUnique([$column]);
                });
            }
        }
    }

    /** Pessoas com o mesmo valor em `$column`: as leads passam para a mais antiga e as outras desaparecem. */
    private function collapseDuplicates(string $column): void
    {
        $duplicated = DB::table('lead_people')
            ->select($column)
            ->whereNotNull($column)
            ->groupBy($column)
            ->havingRaw('COUNT(*) > 1')
            ->pluck($column);

        foreach ($duplicated as $value) {
            $ids = DB::table('lead_people')->where($column, $value)->orderBy('id')->pluck('id')->all();
            $keep = array_shift($ids);

            DB::table('leads')->whereIn('person_id', $ids)->update(['person_id' => $keep]);
            DB::table('lead_people')->whereIn('id', $ids)->delete();

            Log::warning('LF-1137: pessoas duplicadas fundidas antes do índice único.', [
                'column' => $column,
                'kept' => $keep,
                'removed' => $ids,
            ]);
        }
    }
};
