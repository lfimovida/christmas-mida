<?php

namespace App\Services\ProcessTimeline\Sources;

use App\Http\Controllers\ProcessManagementController;
use App\Models\EmailNotificationType;
use App\Models\ProposalEmailLog;
use App\Services\ProcessTimeline\TimelineContext;
use App\Services\ProcessTimeline\TimelineQuery;
use App\Services\ProcessTimeline\TimelineSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * «Automáticos» (antes «Enviados pela plataforma», LF-1469): as notificações
 * do sistema (proposal_email_logs) — pedido de documentos, lembretes,
 * aprovações. Acesso: o do
 * detalhe, como o cartão antigo (que não distingue cargos).
 *
 * A pesquisa de texto cobre assunto e destinatário (o resumo vive em JSON com
 * acentos escapados, onde um LIKE falharia).
 *
 * Os envios sem utilizador por trás não têm «pessoa»: com o filtro de pessoa
 * ligado, esta fonte não devolve nada.
 */
final class PlatformSource extends TimelineSource
{
    public function key(): string { return 'platform'; }
    public function label(): string { return 'Automáticos'; }
    public function rank(): int { return 4; }

    public function allowed(TimelineContext $c): bool
    {
        return true;
    }

    protected function timeExpr(): string { return 'proposal_email_logs.sent_at'; }

    protected function base(TimelineContext $c): Builder
    {
        // LF-1469 (decisão 3): o email que uma PESSOA enviou ao cliente
        // («Enviar email», process_client_email) está em «Emails», numa entrada
        // por envio (ClientEmailSource); aqui ficam só os automáticos. A falha
        // de um desses envios (client_email_failed) fica: é um aviso do sistema.
        return ProposalEmailLog::query()->where('proposal_email_logs.proposal_id', $c->proposal->id)
            ->whereNotNull('proposal_email_logs.sent_at')
            ->where('proposal_email_logs.email_type_key', '!=', \App\Services\ProcessClientEmailService::TYPE_KEY);
    }

    protected function applyFilters(Builder $q, TimelineQuery $f): void
    {
        if ($f->direction === 'in' || $f->direction === 'internal' || $f->person !== null) {
            $q->whereRaw('1 = 0');
        }
        if ($f->search) {
            $like = self::like($f->search);
            $q->where(fn ($w) => $w->where('proposal_email_logs.subject', 'like', $like)
                ->orWhere('proposal_email_logs.recipient_email', 'like', $like)
                ->orWhere('proposal_email_logs.recipient_name', 'like', $like));
        }
    }

    protected function toItems(Collection $rows, TimelineContext $c): array
    {
        $attempted = $rows->map(fn ($l) => $l->context['attempted_type_key'] ?? null)->filter();
        $typeNames = EmailNotificationType::whereIn('key', $rows->pluck('email_type_key')->merge($attempted)->unique())->pluck('name', 'key')->all();
        $fallback = [
            'documents_sent_to_bank'                                => 'Documentação enviada ao banco',
            'client_report_sent'                                    => 'Relatório enviado ao cliente',
            ProcessManagementController::BANK_EMAIL_FAILED_TYPE      => 'Envio ao banco falhou',
            ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE              => 'Envio ao cliente falhou',
            ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE    => 'Nota do processo enviada',
            ProcessManagementController::PROCESS_NOTE_EMAIL_FAILED_TYPE => 'Nota do processo NÃO enviada',
        ];

        return $rows->map(function (ProposalEmailLog $l) use ($typeNames, $fallback) {
            $ctx = $l->context ?? [];
            $failed = in_array($l->email_type_key, [
                ProcessManagementController::BANK_EMAIL_FAILED_TYPE,
                ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE,
                ProcessManagementController::PROCESS_NOTE_EMAIL_FAILED_TYPE,
            ], true) || (bool) ($ctx['failed'] ?? false);
            $title = $l->email_type_key === ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE
                ? ProposalEmailLog::failedRowTitle($l, $typeNames)
                : ($typeNames[$l->email_type_key] ?? $fallback[$l->email_type_key] ?? Str::headline($l->email_type_key));

            // LF-1647: a retirada reutiliza os tipos recusado/expirado; o nome
            // do tipo só serve para esses dois, e a retirada lê-se «retirado».
            if (in_array($l->email_type_key, ['rgpd_consent_rejected', 'rgpd_consent_expired'], true)
                && (in_array($ctx['reason'] ?? null, ['client_withdrew_post_acceptance', 'client_withdrew_partial'], true)
                    || preg_match('/retirad|retirou/iu', (string) $l->subject) === 1)) {
                $title = 'Consentimento RGPD retirado';
            }

            $badges = [];
            if ($ctx['is_manual'] ?? false) {
                $badges[] = 'Manual';
            } elseif (($ctx['is_final_day'] ?? false)) {
                $badges[] = 'Último dia';
            } elseif (isset($ctx['reminder_day'])) {
                $badges[] = 'Dia ' . $ctx['reminder_day'] . (isset($ctx['days_left']) ? ' · faltam ' . $ctx['days_left'] . ((int) $ctx['days_left'] === 1 ? ' dia' : ' dias') : '');
            }

            // LF-100483 (#548): o email de etapa grava a etapa em context.new_stage.
            if (is_string($ctx['new_stage'] ?? null) && $ctx['new_stage'] !== '') {
                $badges[] = 'Etapa: ' . $ctx['new_stage'];
            }
            // LF-1459: o email ao cliente (um registo por destinatário); a cópia vai marcada.
            if ($ctx['cc'] ?? false) {
                $badges[] = 'Cópia';
            }

            return $this->item($l->id, 'out', $l->sent_at, [
                'author'     => ['name' => 'Plataforma', 'role' => 'Automático', 'kind' => 'system'],
                'channel'    => ['kind' => 'system', 'label' => 'Pelo sistema (automático)'],
                'title'      => $title,
                'preview'    => self::preview($ctx['body_preview'] ?? $l->subject),
                'body'       => (string) ($ctx['body_preview'] ?? ''),
                'recipients' => array_values(array_filter([$l->recipient_email && $l->recipient_email !== '—' ? $l->recipient_email : null])),
                // LF-100438: um tipo desligado não «falhou» — não foi enviado.
                'status'     => $failed ? ['key' => 'failed', 'label' => ($ctx['reason'] ?? null) === ProposalEmailLog::REASON_TYPE_OFF ? 'Não enviado' : 'Falhou', 'tone' => 'danger'] : null,
                'meta'       => [
                    'subject'        => $l->subject,
                    'recipient_name' => $l->recipient_name,
                    'error'          => $failed ? ($ctx['error'] ?? $ctx['failure_reason'] ?? null) : null,
                    'attempts'       => (int) ($ctx['attempts'] ?? 0) ?: null,
                    'badges'         => $badges,
                    'insurance_attachment'      => $ctx['insurance_attachment'] ?? null,
                    'insurance_attachment_name' => $ctx['insurance_attachment_name'] ?? null,
                    'type_key'       => $l->email_type_key,
                ],
            ]);
        })->all();
    }
}
