<?php

namespace App\Notifications;

/**
 * LF-252 — aviso a um banco que recebeu o dossier de um processo cujo cliente
 * retirou o consentimento RGPD (art. 17.º, n.º 2, e art. 19.º). Enviado por
 * RgpdConsentWithdrawalService::notifyBanks(), um email por banco, só com o
 * tipo `rgpd_withdrawal_bank_notice` ligado nas Definições de Email.
 */
class RgpdWithdrawalBankNoticeNotification extends BaseNotification
{
    /**
     * Fora do registo automático (LogProposalEmail): o serviço grava ele próprio
     * a linha do histórico, com o assunto expurgado e o nome do banco. O
     * listener gravava uma segunda, com o assunto real (nome do titular) —
     * duas linhas por aviso e o nome no histórico.
     */
    public function logRelatedModel(): ?\Illuminate\Database\Eloquent\Model
    {
        return null;
    }

    protected function getSubject(): string
    {
        $who = trim((string) ($this->data['client_name'] ?? ''));

        $lfNumber = trim((string) ($this->data['bank_internal_number'] ?? ''));

        return 'Retirada de consentimento RGPD'
            .($who !== '' ? ' — '.$who : '')
            .(! empty($this->data['proposal_number']) ? ' (processo '.$this->data['proposal_number'].')' : '')
            // LF-1755: L&F's own number at this bank.
            .($lfNumber !== '' ? ' — Nº L&F '.$lfNumber : '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.rgpd-withdrawal-bank-notice';
    }

    protected function getTypeKey(): string
    {
        return 'rgpd_withdrawal_bank_notice';
    }
}
