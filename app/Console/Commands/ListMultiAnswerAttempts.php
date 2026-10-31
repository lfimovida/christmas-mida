<?php

namespace App\Console\Commands;

use App\Models\AcademyQuizAttemptAnswer;
use App\Models\AcademyQuizQuestion;
use Illuminate\Console\Command;

/**
 * LF-100225 — tentativas já feitas em perguntas com várias respostas certas.
 *
 * Antes de as caixas de seleção existirem, o formando só podia marcar UMA
 * opção nessas perguntas, por isso a resposta gravada não pode estar certa
 * (tudo-ou-nada). Este comando só LISTA essas respostas para o formador as
 * rever à mão: não altera notas nem tentativas.
 */
class ListMultiAnswerAttempts extends Command
{
    protected $signature = 'academia:tentativas-multirresposta {--quiz= : Limitar a um teste (id)}';

    protected $description = 'Lista respostas antigas (opção única) a perguntas com várias respostas certas, para revisão do formador (LF-100225). Só leitura.';

    public function handle(): int
    {
        $questions = AcademyQuizQuestion::with('options')
            ->when($this->option('quiz'), fn ($q, $quiz) => $q->where('quiz_id', $quiz))
            ->get()
            ->filter(fn ($q) => $q->allowsMultipleAnswers());

        if ($questions->isEmpty()) {
            $this->info('Nenhuma pergunta com várias respostas certas.');

            return self::SUCCESS;
        }

        $answers = AcademyQuizAttemptAnswer::with(['attempt.trainee.user:id,name', 'attempt.quiz:id,titulo', 'question:id,pergunta,pontuacao'])
            ->whereIn('question_id', $questions->pluck('id'))
            ->whereNull('selected_option_ids')
            ->whereNotNull('selected_option_id')
            ->whereHas('attempt', fn ($q) => $q->whereIn('status', ['completed', 'graded']))
            ->orderBy('attempt_id')
            ->get();

        $this->table(
            ['Tentativa', 'Formando', 'Teste', 'Pergunta', 'Pontos', 'Estado'],
            $answers->map(fn ($a) => [
                $a->attempt_id,
                $a->attempt->trainee?->user?->name ?? '-',
                $a->attempt->quiz?->titulo ?? '-',
                '#'.$a->question_id.' '.mb_substr((string) $a->question?->pergunta, 0, 40),
                (float) $a->pontuacao_obtida.'/'.(float) $a->question?->pontuacao,
                $a->attempt->status,
            ])->all()
        );
        $this->line($answers->count().' resposta(s) para rever; nada foi alterado.');

        return self::SUCCESS;
    }
}
