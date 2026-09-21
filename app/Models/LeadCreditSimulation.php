<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1137 — a simulação que trouxe uma lead do simulador de crédito público
 * ao Centro de Leads: inputs (montante, valor de aquisição, prazo, datas de
 * nascimento), consentimentos dados no passo de contacto e o que a pessoa
 * pediu (receber por email / contacto de um gestor).
 *
 * É 1:1 com a Lead (a pessoa) e guarda a simulação MAIS RECENTE — quem simula
 * outra vez dentro da mesma lead atualiza-a, os pedidos acumulam-se e
 * `submission_count` conta as vezes. Apagar a lead apaga isto (FK em cascata),
 * que é o que o apagamento RGPD precisa.
 *
 * `legacy_id` é o id que a linha tinha em `credit_simulation_leads` antes da
 * LF-1137 (só nas leads migradas): serve para os links antigos
 * (/admin/leads-simulador/{id}) e para cruzar com o registo de apagamentos.
 */
class LeadCreditSimulation extends Model
{
    protected $fillable = [
        'lead_id',
        'loan_amount',
        'acquisition_value',
        'term_years',
        // LF-100235 — o tipo de financiamento escolhido (aquisição /
        // transferência / medida 100%). `null` nas simulações anteriores a esta
        // coluna: ver financingTypeLabel().
        'financing_type',
        'birth_date_1',
        'birth_date_2',
        'data_consent',
        'privacy_consent',
        'marketing_consent',
        'request_email',
        'request_call',
        'submission_count',
        'last_submitted_at',
        'legacy_id',
    ];

    /** LF-100235 — ver getFinancingTypeLabelAttribute(). */
    protected $appends = ['financing_type_label'];

    protected $casts = [
        'loan_amount' => 'decimal:2',
        'acquisition_value' => 'decimal:2',
        'term_years' => 'integer',
        'birth_date_1' => 'date',
        'birth_date_2' => 'date',
        'data_consent' => 'boolean',
        'privacy_consent' => 'boolean',
        'marketing_consent' => 'boolean',
        'request_email' => 'boolean',
        'request_call' => 'boolean',
        'submission_count' => 'integer',
        'last_submitted_at' => 'datetime',
        'legacy_id' => 'integer',
    ];

    /**
     * LF-100235 — o rótulo PT do tipo de financiamento desta simulação, para o
     * cartão da lead. Vai em `$appends` porque o Centro de Leads serializa o
     * modelo diretamente para o Inertia, e escrever os rótulos outra vez no JSX
     * era a terceira cópia da mesma lista.
     *
     * `null` = simulação anterior a esta coluna, quando o simulador só sabia
     * fazer aquisições: lê-se como aquisição, mas fica dito que é uma suposição,
     * para a Gestora não a confundir com uma escolha do cliente.
     */
    public function getFinancingTypeLabelAttribute(): string
    {
        $label = \App\Services\CreditSimulatorService::financingTypeLabel($this->financing_type);

        return $this->financing_type === null ? $label.' (não registado)' : $label;
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * O pedido numa palavra, para o CSV e para a listagem: «Chamada», «Email»,
     * «Email + Chamada». Vazio nas leads anteriores ao #267, que nasceram sem
     * pedido nenhum.
     */
    public function requestLabel(): string
    {
        return self::requestLabelFor((bool) $this->request_email, (bool) $this->request_call);
    }

    public static function requestLabelFor(bool $requestEmail, bool $requestCall): string
    {
        return match (true) {
            $requestEmail && $requestCall => 'Email + Chamada',
            $requestCall => 'Chamada',
            $requestEmail => 'Email',
            default => '',
        };
    }

    /**
     * Colunas que podem sair para um ecrã ou um CSV — lista EXPLÍCITA e não
     * `toArray()` (LF-1130: nada de colunas técnicas a saírem sozinhas).
     */
    public function toPayload(): array
    {
        return [
            'loan_amount' => $this->loan_amount !== null ? (float) $this->loan_amount : null,
            'acquisition_value' => $this->acquisition_value !== null ? (float) $this->acquisition_value : null,
            'term_years' => $this->term_years,
            'birth_date_1' => $this->birth_date_1?->format('Y-m-d'),
            'birth_date_2' => $this->birth_date_2?->format('Y-m-d'),
            'data_consent' => (bool) $this->data_consent,
            'privacy_consent' => (bool) $this->privacy_consent,
            // A caixa que a pessoa carregou NAQUELE momento; o estado canónico
            // (duplo opt-in, retirada) é o marketing_state da lead.
            'marketing_consent' => (bool) $this->marketing_consent,
            'request_email' => (bool) $this->request_email,
            'request_call' => (bool) $this->request_call,
            'request_label' => $this->requestLabel(),
            'submission_count' => (int) $this->submission_count,
            'last_submitted_at' => $this->last_submitted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
