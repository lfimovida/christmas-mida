<?php

namespace App\Notifications;

/** LF-1773 (D) — internal notice: a person says they did not authorise the emission wizard's CC reading. */
class InsuranceCcReadContestedNotification extends BaseNotification
{
    protected function getSubject(): string
    {
        return 'Seguros: '.($this->data['person'] ?? 'uma pessoa').' diz que não autorizou a leitura do CC — Proposta '.($this->data['proposal_number'] ?? '');
    }

    protected function getView(): string
    {
        return 'emails.notifications.insurance-cc-read-contested';
    }

    protected function getTypeKey(): string
    {
        return 'insurance_cc_read_contested';
    }
}
