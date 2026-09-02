<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

// LF-264 — lead capturado no simulador de crédito público. Auto-contido: sem
// FK para proposals (ver migration).
//
// LF-100171 — a lead já NÃO nasce antes dos resultados: nasce no passo
// opcional de contacto, depois de a pessoa ver a simulação, e só com pelo
// menos um contacto (email ou telefone) e os consentimentos RGPD. `name`,
// `email` e `phone` são por isso nullable — nunca os três ao mesmo tempo.
// `request_email` / `request_call` dizem o que a pessoa pediu nesse passo.
class CreditSimulationLead extends Model
{
    protected $fillable = [
        'name',
        'email',
        'phone',
        'data_consent',
        'privacy_consent',
        'marketing_consent',
        'request_email',
        'request_call',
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
        'request_email' => 'boolean',
        'request_call' => 'boolean',
        'loan_amount' => 'decimal:2',
        'acquisition_value' => 'decimal:2',
        'term_years' => 'integer',
        'birth_date_1' => 'date',
        'birth_date_2' => 'date',
        'assigned_at' => 'datetime',
    ];

    // -------------------------------------------------------------- LF-1131

    /**
     * A quem a lead está atribuída (null = "por atribuir").
     *
     * `assigned_user_id` está DELIBERADAMENTE fora do $fillable: a atribuição
     * só se escreve pela ação `assign` do controlador, que valida o destinatário
     * contra o conjunto de candidatos e deixa auditoria. Fillable, um
     * mass-assign distraído noutro sítio dava acesso a dados pessoais a quem
     * calhasse — porque estar atribuído É o que dá acesso (ver scopeVisibleTo).
     */
    public function assignedUser()
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Histórico de atribuições, mais recente primeiro.
     */
    public function assignments()
    {
        return $this->hasMany(CreditSimulationLeadAssignment::class, 'lead_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * O caminho de acesso RESTRITO (decisão do Francisco, 29/08).
     *
     * Quem tem um dos papéis do CreditLeadsManagementAccess vê tudo. Quem não
     * tem só vê as leads que lhe foram atribuídas — nunca a listagem inteira.
     *
     * Isto é um SCOPE e não mais um nome na lista de papéis precisamente porque
     * a diferença é essa: o consultor a quem a Super Gestor(a) entrega uma lead
     * não passa a ver as leads todas, passa a ver AQUELA. Alargar ALLOWED_ROLES
     * para o deixar entrar dar-lhe-ia a base de dados de contactos inteira.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (\App\Http\Middleware\CreditLeadsManagementAccess::hasFullAccess($user)) {
            return $query;
        }

        // Sem utilizador, o id 0 não existe: o conjunto visível é vazio.
        return $query->where('assigned_user_id', $user?->id ?? 0);
    }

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
     * O estado de marketing desta pessoa, lido do registo canónico (#209).
     *
     * Quatro respostas, e a diferença entre elas tem peso legal:
     *   'confirmed' — deu, confirmou pelo email e não retirou. É a ÚNICA que
     *                 autoriza um envio (ver MarketingConsent::isActive);
     *   'pending'   — carregou na caixa mas nunca confirmou o duplo opt-in;
     *   'withdrawn' — retirou, pelo link de cancelamento ou pelo painel;
     *   'declined'  — respondeu que não;
     *   'unknown'   — nunca foi perguntado (leads anteriores ao #209, ou uma
     *                 escrita no registo que falhou).
     *
     * Lê-se a linha mais recente do email — que é o critério do latestFor() do
     * #195/#209 — em vez da flag da lead, porque a flag congela a submissão e
     * não acompanha nem a confirmação nem a retirada.
     */
    public function marketingState(): string
    {
        $email = mb_strtolower(trim((string) $this->email));

        if ($email === '') {
            return $this->marketing_consent ? 'pending' : 'declined';
        }

        $consent = MarketingConsent::latestFor($email);

        if (!$consent) {
            // Sem linha no registo — uma lead anterior ao #209, ou uma escrita
            // que falhou — a flag da própria lead é a única prova que existe.
            // Uma recusa continua a ser uma recusa ("Não"): esconder isso atrás
            // de "sem registo" apagava a resposta que a pessoa deu. Um "sim"
            // sem linha nenhuma, esse, não pode valer mais do que "por
            // confirmar" — não há confirmação nem forma de a pessoa cancelar.
            return $this->marketing_consent ? 'pending' : 'declined';
        }

        if (!$consent->consented) {
            return 'declined';
        }

        if ($consent->withdrawn_at !== null) {
            return 'withdrawn';
        }

        return $consent->confirmed_at !== null ? 'confirmed' : 'pending';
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
            // A caixa que a pessoa carregou no formulário. Continua aqui porque
            // é o que ficou registado NAQUELE momento — mas já NÃO é a resposta
            // à pergunta "podemos mandar-lhe marketing?". Ver marketing_state.
            'marketing_consent' => (bool) $this->marketing_consent,
            // O ESTADO CANÓNICO, do registo de marketing (#209).
            //
            // Desde o duplo opt-in, carregar na caixa é só metade: a permissão
            // exige confirmed_at e ausência de withdrawn_at. Sem isto o ecrã e
            // o CSV diziam "Sim" a quem nunca confirmou — e a quem já se tinha
            // descartado pelo link de cancelamento, que nunca mexe na flag da
            // lead. E o CSV é precisamente a lista de onde alguém enviaria uma
            // campanha.
            'marketing_state' => $this->marketingState(),
            // LF-100171 — o que a pessoa pediu no passo de contacto: receber a
            // simulação por email e/ou ser contactada por um gestor. É a razão
            // de a lead existir, e é o que a GC precisa de saber para o
            // follow-up.
            'request_email' => (bool) $this->request_email,
            'request_call' => (bool) $this->request_call,
            'loan_amount' => $this->loan_amount !== null ? (float) $this->loan_amount : null,
            'acquisition_value' => $this->acquisition_value !== null ? (float) $this->acquisition_value : null,
            'term_years' => $this->term_years,
            'birth_date_1' => $this->birth_date_1?->format('Y-m-d'),
            'birth_date_2' => $this->birth_date_2?->format('Y-m-d'),
            // Atribuição: quem faz o follow-up, quem o decidiu e quando. São
            // nomes de utilizadores INTERNOS — não são dados do titular da
            // lead, e por isso não mudam nada no que o RGPD obriga a apagar.
            'assigned_user_id' => $this->assigned_user_id !== null ? (int) $this->assigned_user_id : null,
            'assigned_user_name' => $this->assignedUser?->name,
            'assigned_by_name' => $this->assignedBy?->name,
            'assigned_at' => $this->assigned_at?->format('Y-m-d H:i:s'),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
