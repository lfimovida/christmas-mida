<?php

namespace App\Notifications;

/**
 * LF-100642 — o código de uso único que confirma a retirada do consentimento
 * RGPD. Enviado por RgpdWithdrawalCode, sem cópias (NO_COPY_KEYS), e sempre
 * com notifyNow: o código nunca passa pela fila (jobs/failed_jobs).
 */
class RgpdWithdrawalCodeNotification extends BaseNotification
{
    /**
     * Fora do registo automático (LogProposalEmail): o histórico do processo,
     * que a equipa lê, não fica com o código.
     */
    public function logRelatedModel(): ?\Illuminate\Database\Eloquent\Model
    {
        return null;
    }

    protected function getSubject(): string
    {
        return 'Código de confirmação da retirada de consentimento — Grupo L&F';
    }

    protected function getView(): string
    {
        return 'emails.notifications.rgpd-withdrawal-code';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_withdrawal_code';
    }
}
