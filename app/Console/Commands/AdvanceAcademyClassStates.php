<?php

namespace App\Console\Commands;

use App\Models\AcademyClass;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * LF-16 — transição automática do estado das turmas.
 *
 * Uma turma nasce "Agendada" (scheduled) e SÓ mudava de estado se alguém a
 * editasse à mão. Não havia nada que a fizesse arrancar sozinha na data de
 * início, por isso uma turma cuja data de início já passou ficava presa em
 * "Agendada" — e tudo o que depende do estado "Em Curso" (in_progress), como o
 * acesso e a entrega dos testes na área do formador, ficava bloqueado.
 *
 * Este comando fecha essa costura: corre de hora a hora e passa a "Em Curso"
 * todas as turmas agendadas cuja data de início (dia de Lisboa) já chegou. É idempotente (só
 * toca em turmas ainda "scheduled") e não mexe em turmas canceladas/concluídas.
 *
 * Uma turma "Agendada" cuja data de FIM também já passou não é tocada (só
 * listada): arrancá-la meses depois não é o que aconteceu.
 *
 * A transição "Em Curso" → "Concluída" continua a ser feita à mão (fecho de
 * turma pelo Diretor de Academia), como hoje — não é o que este ponto pede.
 */
class AdvanceAcademyClassStates extends Command
{
    protected $signature = 'academy:advance-class-states {--dry-run : Mostra o que seria alterado sem escrever}';

    protected $description = 'Passa as turmas Agendadas a Em Curso quando a data de início chega (LF-16). Sem isto, os testes na área do formador ficam bloqueados.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // O «hoje» é o de Lisboa (AcademyClass::CALENDAR_TIMEZONE), não o do
        // contentor: com APP_TIMEZONE=UTC, a corrida das 00:10 de Lisboa no
        // verão ainda via o dia anterior e a turma só arrancava um dia depois.
        $today = now(AcademyClass::CALENDAR_TIMEZONE)->toDateString();

        // Uma turma «Agendada» cujo fim também já passou não arrancou: ficou
        // esquecida. Pô-la «Em Curso» meses depois contaria-a como turma ativa
        // (painel da Academia) e o fecho é à mão; fica como está e é listada.
        $due = AcademyClass::where('status', 'scheduled')
            ->whereNotNull('start_date')
            ->whereDate('start_date', '<=', $today)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
            ->get();

        $stale = AcademyClass::where('status', 'scheduled')
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<', $today)
            ->get();
        foreach ($stale as $class) {
            $this->warn("  [IGNORADA] Turma #{$class->id} «{$class->nome}» ainda Agendada mas já terminou a {$class->end_date?->toDateString()} — fechar ou reagendar à mão.");
        }
        if ($stale->isNotEmpty() && ! $dryRun) {
            // A saída do schedule:work não vai para lado nenhum: fica no log.
            Log::warning('LF-16: turmas ainda Agendadas mas já terminadas — ignoradas; fechar ou reagendar à mão.', [
                'class_ids' => $stale->pluck('id')->all(),
            ]);
        }

        if ($due->isEmpty()) {
            $this->info('Nenhuma turma a transitar para Em Curso.');

            return self::SUCCESS;
        }

        $this->info("A transitar {$due->count()} turma(s) de Agendada → Em Curso.".($dryRun ? ' [DRY RUN]' : ''));

        foreach ($due as $class) {
            $tag = $dryRun ? 'DRY' : 'OK';
            $this->line("  [{$tag}] Turma #{$class->id} «{$class->nome}» (início {$class->start_date?->toDateString()}) → Em Curso");

            if (! $dryRun) {
                $class->update(['status' => 'in_progress']);
            }
        }

        if (! $dryRun) {
            Log::info('LF-16: turmas transitadas para Em Curso pela data de início.', [
                'count' => $due->count(),
                'class_ids' => $due->pluck('id')->all(),
            ]);
        }

        return self::SUCCESS;
    }
}
