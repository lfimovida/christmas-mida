<?php

namespace App\Support;

use App\Exceptions\AccountHasRetainedRecordsException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-100432 — uma conta com registos que a L&F tem de conservar não se apaga.
 *
 * `users` é pai, com ON DELETE CASCADE, de `commissions`, `commission_receipts`,
 * `commission_policies`, `salary_payments`, `proposals` (creator_id), … Apagar
 * a linha do utilizador levava consigo as comissões PAGAS, os recibos e os
 * processos dos clientes. Desde 30/09 (decisão do André) não há apagamento em
 * self-service: a equipa de desenvolvimento apaga a conta a pedido, pelo
 * modelo — é esse o caminho que esta guarda protege.
 * Os registos financeiros têm obrigação legal de conservação
 * (contabilística/fiscal), que se sobrepõe ao direito ao apagamento (RGPD
 * art. 17.º, n.º 3, al. b)); os de outras pessoas não são da conta de quem
 * a apaga.
 *
 * Regra: se QUALQUER uma das colunas abaixo apontar para o utilizador, a conta
 * não é apagada — nem pelo próprio, nem por código futuro (o `deleting` do
 * modelo `User` chama `assertDeletable`). O caminho para quem sai é o arquivo
 * («Inactive», StaffController::archive), que não apaga nada.
 *
 * Limite conhecido: um DELETE em SQL cru não passa pelo modelo; as FKs em
 * cascata continuam na BD (mudá-las para RESTRICT é uma migração à parte).
 */
final class AccountDeletionGuard
{
    /**
     * [tabela, coluna que aponta para users.id, o que o log regista].
     *
     * Duas famílias:
     *  - registos financeiros com obrigação de conservação (comissões,
     *    recibos, pagamentos, dívidas de estornos, contrato);
     *  - registos de OUTRAS pessoas que a cascata levava com a conta de quem
     *    os criou (processos de clientes e as suas notas, a estrutura de
     *    equipa de que dependem as comissões dos outros, avaliações e
     *    conteúdos de formação usados por outros).
     *
     * `commission_adjustments.*` é RESTRICT, não cascata: sem entrada aqui o
     * DELETE falhava com 500 DEPOIS do logout.
     */
    public const RETAINED = [
        ['commissions', 'user_id', 'comissões'],
        ['commission_receipts', 'user_id', 'recibos de comissões'],
        ['commission_policies', 'user_id', 'detalhe de comissões'],
        ['commission_fundings', 'user_id', 'comissões de crédito'],
        ['commission_adjustments', 'created_by', 'ajustes de comissões'],
        ['commission_adjustments', 'updated_by', 'ajustes de comissões'],
        ['cancellation_debt_balances', 'user_id', 'dívidas de estornos'],
        ['retention_funds', 'user_id', 'fundos de retenção'],
        ['salary_payments', 'user_id', 'pagamentos'],
        ['salary_payments', 'created_by', 'pagamentos'],
        ['commission_setting_audits', 'changed_by', 'histórico de definições de comissões'],
        // commission_settings leva em cascata a auditoria das alterações às
        // regras da pessoa (escrita pela administração).
        ['commission_settings', 'user_id', 'regras de comissão'],
        ['consultant_contracts', 'user_id', 'contrato'],
        ['proposals', 'creator_id', 'processos de clientes'],
        ['process_notes', 'user_id', 'notas em processos de clientes'],
        ['supervisions', 'supervisor_id', 'estrutura de equipa'],
        // academy_trainers leva em cascata os quizzes e os horários do
        // formador, e com eles as tentativas e as presenças dos formandos.
        ['academy_trainers', 'user_id', 'registos de formação de outras pessoas'],
        ['academy_module_evaluations', 'evaluated_by', 'registos de formação de outras pessoas'],
        ['candidate_notes', 'user_id', 'registos de formação de outras pessoas'],
        ['post_training_form_submissions', 'sent_by', 'registos de formação de outras pessoas'],
        ['post_training_notes', 'user_id', 'registos de formação de outras pessoas'],
        ['post_training_question_sets', 'created_by', 'registos de formação de outras pessoas'],
        ['post_training_question_set_versions', 'created_by', 'registos de formação de outras pessoas'],
    ];

    /**
     * As outras FKs para `users` que não são SET NULL: dados da própria
     * pessoa, sem obrigação de conservação, que podem ir com a conta. A
     * decisão fica escrita; AccountDeletionRetentionTest falha quando aparece
     * uma FK nova que não esteja numa das duas listas, ou quando uma destas
     * tabelas passa a levar em cascata uma tabela que não está autorizada.
     */
    public const NOT_RETAINED = [
        'academy_video_feedback.user_id' => 'reações da própria pessoa aos vídeos',
        // LF-1712: a agenda de trabalho da própria pessoa; apagada também pelo
        // User::deleting (no DEV há MyISAM, onde a cascata não existe).
        'agenda_entries.owner_user_id' => 'agenda de trabalho da própria pessoa',
        'academy_video_notes.user_id' => 'notas pessoais nos vídeos',
        'academy_video_progress.user_id' => 'progresso pessoal nos vídeos',
        'academy_video_questions.user_id' => 'perguntas da própria pessoa nos vídeos (e as respostas a elas)',
        'document_user.user_id' => 'partilha de documentos com a pessoa (o documento fica)',
        'feature_visits.user_id' => 'telemetria de uso',
        // LF-1553: visto/saltado e a versão de cada visita guiada.
        'guided_tour_progress.user_id' => 'progresso da própria pessoa nas visitas guiadas',
        // LF-1404: o resumo das simulações de crédito que a própria pessoa
        // fez no simulador interno (sem dados do cliente; sem filhos).
        'internal_credit_simulations.user_id' => 'resumo das simulações de crédito internas da própria pessoa',
        // LF-1558: apagados pelo User::deleting (MarketingStudioGeneration::purgeForUser),
        // linhas e ficheiros, também em MyISAM onde a cascata não existe.
        'marketing_studio_generations.user_id' => 'pedidos e imagens da própria pessoa no Estúdio de Marketing',
        'mida_channel_identities.user_id' => 'contas externas (Discord/WhatsApp/Telegram) ligadas à própria pessoa',
        'mida_conversations.user_id' => 'conversas da própria pessoa com a Mida',
        'mida_memories.user_id' => 'memórias da Mida sobre a própria pessoa',
        'notification_preferences.user_id' => 'preferências da própria pessoa',
        'performance_analyses.user_id' => 'auto-avaliação mensal da própria pessoa',
        'policy_risk_alerts.user_id' => 'avisos de risco mostrados à pessoa (pop-up)',
        'post_training_form_submissions.user_id' => 'respostas da própria pessoa ao pós-formação (e as notas sobre elas)',
        // LF-324: rascunhos da emissão guardados na conta (só o dono os vê;
        // expiram em 30 dias e vão com a conta).
        'proposal_drafts.user_id' => 'rascunhos de emissão da própria pessoa (expiram em 30 dias)',
        'role_history.user_id' => 'histórico de cargos da própria pessoa (sem comissões, não é usado)',
        'supervisions.user_id' => 'quem supervisionava a própria pessoa (sem comissões, não é usado)',
        'vouchers.user_id' => 'vales entregues à própria pessoa',
        'wallet_threshold_history.user_id' => 'histórico do limiar de carteira da própria pessoa',
    ];

    /**
     * O que impede o apagamento, sem repetições (vazio = pode apagar).
     *
     * @return list<string>
     */
    public static function retainedRecords(User $user): array
    {
        $found = [];

        foreach (self::RETAINED as [$table, $column, $label]) {
            if (DB::table($table)->where($column, $user->getKey())->exists()) {
                $found[$label] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * @param  array<string, mixed>  $context  quem pediu e por onde (fica no log)
     *
     * @throws AccountHasRetainedRecordsException
     */
    public static function assertDeletable(User $user, array $context = []): void
    {
        $records = self::retainedRecords($user);

        if ($records !== []) {
            Log::warning('Recusado o apagamento de uma conta com registos a conservar (LF-100432)', $context + [
                'user_id' => $user->getKey(),
                'records' => $records,
            ]);

            throw new AccountHasRetainedRecordsException($records);
        }
    }
}
