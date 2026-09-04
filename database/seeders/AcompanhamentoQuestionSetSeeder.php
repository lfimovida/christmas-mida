<?php

namespace Database\Seeders;

use App\Models\PostTrainingQuestion;
use App\Models\PostTrainingQuestionSet;
use App\Models\PostTrainingQuestionSetVersion;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * LF-262 — Seeds the canonical "Formulário de Acompanhamento de 30 dias"
 * question set exactly as designed in the Adobe XD (academia-fase1 screen 05,
 * "ACADEMIA - ACOMPANHAMENTO - SE SIM").
 *
 * Idempotent: only seeds when no active question set exists, so it never
 * clobbers a set the Diretor(a) de Academia has already curated in production.
 */
class AcompanhamentoQuestionSetSeeder extends Seeder
{
    /**
     * The 30-day follow-up questions, in the exact order of the XD (screen 05).
     */
    public const QUESTIONS = [
        'Número do consultor ou diretor de equipa?',
        'Como avalia o próprio desempenho no último período?',
        'Quantos clientes potenciais abordou no último período?',
        'Quanto simulou em valor de API?',
        'Quantas vendas fechou no último período? Valor em API?',
        'Quais foram os principais desafios que enfrentou durante o último período e como os superou?',
        'Quanto tempo dedicou?',
        'Quando fechou negócio, pediu referências?',
        'Que tipo e como lida com objeções de clientes em potencial?',
        'Sente-se confortável com o conhecimento sobre os nossos produtos/serviços?',
        'Está no caminho certo para atingir as suas metas de vendas?',
        'Se não, quais medidas está a tomar para melhorar o seu desempenho?',
        'Identificou áreas em que gostaria de melhorar? Como a empresa pode apoiar o seu desenvolvimento?',
        'Está a seguir a nossa estratégia de vendas e processos estabelecidos?',
        'O seu DE acompanhou-o?',
        'Quem são os 5 contactos? Qual é a simulação?',
        'Que tipo de formando? (Consultor / Mediador Ligado ou Diretor de Equipa)',
        'Quantas apresentações fez no último período da L&F?',
        'Nestas apresentações feitas, qual o perfil das pessoas que abordou (imobiliárias, desempregados, funcionários...)?',
        'Que tipo de acompanhamento recebeu do DDJ?',
        'Como pode a L&F ajudar a aumentar a sua estrutura?',
    ];

    public function run(): void
    {
        if (PostTrainingQuestionSet::where('is_active', true)->exists()) {
            return;
        }

        // whereHas (not spatie's role() scope) so a guard missing one of these
        // role names doesn't throw — keeps the seeder safe on lean test DBs.
        $creatorId = User::whereHas('roles', function ($q) {
            $q->whereIn('name', ['AcademyDirector', 'CEO', 'SuperAdmin']);
        })->value('id')
            ?? User::query()->value('id');

        DB::transaction(function () use ($creatorId) {
            $set = PostTrainingQuestionSet::create([
                'name' => 'Formulário de Acompanhamento de 30 dias',
                'description' => 'Preenchido pelo Diretor(a) de Academia a cada acompanhamento telefónico ao consultor/diretor de equipa.',
                'is_active' => true,
                'created_by' => $creatorId,
            ]);

            $version = PostTrainingQuestionSetVersion::create([
                'question_set_id' => $set->id,
                'version_number' => 1,
                'is_active' => true,
                'created_by' => $creatorId,
            ]);

            foreach (self::QUESTIONS as $order => $text) {
                PostTrainingQuestion::create([
                    'question_set_version_id' => $version->id,
                    'question_text' => $text,
                    'order' => $order,
                ]);
            }
        });
    }
}
