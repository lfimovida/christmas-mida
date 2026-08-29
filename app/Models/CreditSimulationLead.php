<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

// LF-264 — lead capturado no simulador de crédito público antes de mostrar
// resultados. Auto-contido: sem FK para proposals (ver migration).
class CreditSimulationLead extends Model
{
    protected $fillable = [
        'name',
        'email',
        'phone',
        'data_consent',
        'privacy_consent',
        'marketing_consent',
        'loan_amount',
        'acquisition_value',
        'term_years',
        'birth_date_1',
        'birth_date_2',
    ];

    protected $casts = [
        'data_consent' => 'boolean',
        'privacy_consent' => 'boolean',
        'marketing_consent' => 'boolean',
        'loan_amount' => 'decimal:2',
        'acquisition_value' => 'decimal:2',
        'term_years' => 'integer',
        'birth_date_1' => 'date',
        'birth_date_2' => 'date',
    ];

    // -------------------------------------------------------------- LF-1131

    /**
     * Pesquisa da listagem: nome, email ou telefone.
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';

        return $query->where(function (Builder $q) use ($like) {
            $q->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone', 'like', $like);
        });
    }

    /**
     * GANCHO DE RETENÇÃO (LF-100135) — NÃO apaga nada.
     *
     * Devolve as leads que JÁ passaram do prazo de retenção configurado em
     * config('credit_simulator.lead_retention_months'). Enquanto esse prazo for
     * null — que é o estado atual, porque a política do §6 ainda não foi
     * decidida — o scope devolve deliberadamente um conjunto VAZIO: nenhuma
     * rotina construída sobre ele pode apagar leads por engano.
     *
     * Quando a LF-100135 fixar o prazo: configurar os meses e escrever o
     * comando que faz `CreditSimulationLead::retentionDue()->delete()` (e que
     * deve escrever as linhas de auditoria em credit_simulation_lead_deletions,
     * como faz o apagamento manual).
     */
    public function scopeRetentionDue(Builder $query, ?int $months = null): Builder
    {
        $months = $months ?? config('credit_simulator.lead_retention_months');

        if (!$months || $months < 1) {
            // Sem política definida → nada está "vencido".
            return $query->whereRaw('1 = 0');
        }

        return $query->where('created_at', '<', now()->subMonths($months));
    }

    /**
     * Colunas que podem sair da base de dados para um ecrã, um CSV ou um email.
     *
     * Lista EXPLÍCITA e não `$lead->toArray()`: a LF-1130 é exatamente o padrão
     * contrário (dados a mais no payload). Se algum dia se acrescentarem
     * colunas técnicas à tabela (ip_address, user_agent, referer, …) elas NÃO
     * passam a aparecer sozinhas — têm de ser adicionadas aqui de propósito, e
     * dados de dispositivo/rede não devem ser.
     */
    public function toAdminPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            // Consentimentos + a evidência que existe: o momento em que foram
            // dados é o próprio momento da submissão (created_at) — não há
            // assinatura nem IP guardados, e é isso que a página diz.
            'data_consent' => (bool) $this->data_consent,
            'privacy_consent' => (bool) $this->privacy_consent,
            'marketing_consent' => (bool) $this->marketing_consent,
            'loan_amount' => $this->loan_amount !== null ? (float) $this->loan_amount : null,
            'acquisition_value' => $this->acquisition_value !== null ? (float) $this->acquisition_value : null,
            'term_years' => $this->term_years,
            'birth_date_1' => $this->birth_date_1?->format('Y-m-d'),
            'birth_date_2' => $this->birth_date_2?->format('Y-m-d'),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
