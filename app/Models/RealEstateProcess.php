<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Processo de Imobiliário (LF-1166 — F0/F1/F2 do épico LF-1148).
 *
 * O irmão imobiliário do processo de crédito (Proposal, sector 2): um funil por
 * imóvel/proprietário, pendências automáticas por etapa com override manual,
 * histórico de etapa, notas, lembretes diários ao proprietário e RGPD por link
 * público. As constantes desta classe são a única fonte das etapas, das
 * prioridades e da regra «de que lado está a pendência» — o frontend recebe-as
 * como props em vez de as repetir.
 */
class RealEstateProcess extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'business_sector_id' => 'integer',
        'house_id' => 'integer',
        'creator_id' => 'integer',
        'assigned_user_id' => 'integer',
        'supervisor_id' => 'integer',
        'listing_contract_document_id' => 'integer',
        'listing_contract_draft_document_id' => 'integer',
        'listing_contract_registered_by' => 'integer',
        'pending_side_manual' => 'boolean',
        'reminders_enabled' => 'boolean',
        'issued_at' => 'datetime',
        'listing_contract_starts_at' => 'date',
        'listing_contract_ends_at' => 'date',
        'listing_contract_registered_at' => 'datetime',
        'listing_commission_pct' => 'decimal:2',
        'last_reminder_sent_on' => 'date',
        'escriturado_at' => 'datetime',
        'closed_at' => 'datetime',
        // LF-100242 — marketing do imóvel e avanço automático das etapas.
        'marketing_listing_text_updated_by' => 'integer',
        'marketing_listing_text_updated_at' => 'datetime',
        'auto_advance_enabled' => 'boolean',
        // LF-100244 — ligação à análise de crédito.
        'credit_proposal_id' => 'integer',
        'credit_offer_id' => 'integer',
        // LF-100383 — the property-documents round, closed by a button.
        'property_docs_approved_at' => 'datetime',
        'property_docs_approved_by' => 'integer',
        'property_docs_returned_at' => 'datetime',
        'property_docs_returned_by' => 'integer',
        'credit_handoff_at' => 'datetime',
        'credit_handoff_by' => 'integer',
        'credit_approval_document_id' => 'integer',
        'credit_approval_registered_at' => 'datetime',
        'credit_approval_registered_by' => 'integer',
    ];

    /** Slug do sector de negócio criado pelo BusinessSectorSeeder. */
    public const SECTOR_SLUG = 'real-estate';

    /** O funil, pela ordem da secção 1 da spec (LF-1148). */
    public const STAGES = [
        'Novo',
        // Entre «Novo» e «Angariação»: o pedido saiu e a bola é do
        // proprietário. Sem ela, «Angariação do Imóvel» cobria dois estados
        // que se chateiam de maneira diferente — à espera da assinatura, e
        // assinado mas à espera do contrato — e o contador do funil não
        // distinguia um do outro (Ricardo, 22/09/2026).
        'Consentimento RGPD',
        'Angariação do Imóvel',
        'Requisição de Documentos do Imóvel',
        'Marketing do Imóvel',
        'Anúncio do Imóvel',
        'Propostas Recebidas',
        'CPCV',
        'Processo em Análise de Crédito',
        'Escriturado',
    ];

    /** Estados terminais do cartão «Em que etapa se encontra…». */
    public const TERMINAL_STAGES = ['Não Qualificado', 'Recusado', 'Expirado'];

    /**
     * Etapas que fecham o processo. «Escriturado» é simultaneamente a última
     * etapa do funil e o estado concluído — o agrupador chama-se sempre
     * «Escriturados» (Margarida, 09/09; nunca «Convertidas»).
     */
    public const COMPLETED_STAGES = ['Escriturado', 'Não Qualificado', 'Recusado', 'Expirado'];

    /** slug da rota «concluídos» => etapa. */
    public const COMPLETED_SLUGS = [
        'escriturados' => 'Escriturado',
        'nao-qualificados' => 'Não Qualificado',
        'recusados' => 'Recusado',
        'expirados' => 'Expirado',
    ];

    /** Prioridades, com as cores do XD (ecrã 47/48). */
    public const PRIORITIES = ['muito_alta', 'alta', 'media', 'baixa'];

    public const PRIORITY_LABELS = [
        'muito_alta' => 'Muito Alta',
        'alta' => 'Alta',
        'media' => 'Média',
        'baixa' => 'Baixa',
    ];

    /** Lados da pendência: L&F (gestão/back-office), C (consultor), Proprietário. */
    public const PENDING_SIDES = ['LF', 'C', 'Proprietário'];

    /**
     * De que lado está a pendência em cada etapa. Decisão do agente (LF-1166):
     * o proprietário tem a bola quando lhe falta assinar (RGPD/contrato),
     * entregar os documentos do imóvel ou decidir sobre propostas; o consultor
     * quando o processo acaba de nascer; a L&F no marketing, anúncio, CPCV e
     * análise de crédito. Terminais mapeiam para null — o lado fica congelado.
     */
    public const STAGE_TO_PENDING_SIDE = [
        'Novo' => 'C',
        'Consentimento RGPD' => 'Proprietário',
        'Angariação do Imóvel' => 'Proprietário',
        'Requisição de Documentos do Imóvel' => 'Proprietário',
        'Marketing do Imóvel' => 'LF',
        'Anúncio do Imóvel' => 'LF',
        'Propostas Recebidas' => 'Proprietário',
        'CPCV' => 'LF',
        'Processo em Análise de Crédito' => 'LF',
        'Escriturado' => null,
        'Não Qualificado' => null,
        'Recusado' => null,
        'Expirado' => null,
    ];

    /**
     * Última etapa alcançável sem RGPD assinado e contrato de angariação
     * carregado. Tudo o que vem a seguir no funil exige os dois (F2).
     */
    public const GATE_STAGE = 'Angariação do Imóvel';

    /**
     * Etapa a partir da qual o imóvel é ANUNCIADO no site público
     * (Margarida, 09/09: «publicado logo ao entrar em Anúncio do Imóvel»).
     */
    public const ADVERTISING_STAGE = 'Anúncio do Imóvel';

    /**
     * As etapas em que o imóvel está anunciado — LF-100243.
     *
     * A resposta da Margarida (09/09) dá a entrada e a saída em linguagem de
     * negócio: entra em «Anúncio do Imóvel», sai quando fica **vendido,
     * reservado ou cancelado**. Essas três palavras traduzem-se assim no funil:
     *
     *  - **vendido**   → `Escriturado`
     *  - **reservado** → `CPCV` e o que vem depois (uma promessa de compra e
     *    venda tira o imóvel do mercado)
     *  - **cancelado** → os três estados terminais
     *
     * Fica de fora dessa leitura uma etapa só: `Propostas Recebidas`. Receber
     * propostas não tira o imóvel do mercado — continua à venda enquanto o
     * proprietário decide —, por isso continua anunciado.
     *
     * **A tradução «reservado = CPCV» é nossa, não da Margarida** (pergunta em
     * aberto no PR). Está aqui numa constante só, e é daqui que saem tanto a
     * consulta do site público como a frase do ecrã: se a L&F responder outra
     * coisa, muda-se esta lista e não há mais nada a acertar.
     */
    public const ADVERTISED_STAGES = ['Anúncio do Imóvel', 'Propostas Recebidas'];

    /**
     * Porque é que o imóvel saiu (ou vai sair) do site, na palavra que a
     * Margarida usou. Chave = etapa; valor = a palavra dela.
     */
    public const ADVERTISING_EXIT_REASONS = [
        'CPCV' => 'reservado',
        'Processo em Análise de Crédito' => 'reservado',
        'Escriturado' => 'vendido',
        'Não Qualificado' => 'cancelado',
        'Recusado' => 'cancelado',
        'Expirado' => 'cancelado',
    ];

    /** A etapa anuncia o imóvel no site público? */
    public static function stageAdvertises(?string $stage): bool
    {
        return in_array($stage, self::ADVERTISED_STAGES, true);
    }

    /**
     * Este processo manda anunciar o imóvel?
     *
     * É **derivado da etapa**, nunca guardado. Um campo `publicado` teria de
     * ser sincronizado em cada mudança de etapa e ficaria a dizer «publicado»
     * sobre um processo que já foi escriturado — exactamente a família de
     * defeitos que a F3 produziu quatro vezes.
     */
    public function advertises(): bool
    {
        return self::stageAdvertises($this->stage);
    }

    /** A palavra com que o imóvel saiu do site, ou null se ainda lá está. */
    public function advertisingExitReason(): ?string
    {
        return self::ADVERTISING_EXIT_REASONS[$this->stage] ?? null;
    }

    public const CONTRACT_TYPES = ['exclusivo', 'aberto'];

    public const CONTRACT_TYPE_LABELS = ['exclusivo' => 'Exclusivo', 'aberto' => 'Aberto'];

    /**
     * The terms a listing contract cannot go out or be registered without:
     * the fee, the duration and whether it is exclusive (Lei 15/2013, art.
     * 16.º). Exclusivity in particular is never implied — it binds the owner
     * to pay the fee even when the sale happens elsewhere.
     */
    public const CONTRACT_TERM_LABELS = [
        'listing_contract_type' => 'o tipo (exclusivo ou aberto)',
        'listing_commission_pct' => 'a comissão',
        'listing_contract_starts_at' => 'a data de início',
        'listing_contract_ends_at' => 'a data de fim',
    ];

    public const DEFAULT_REMINDER_TIME = '12:00';

    public const OFFICE_TIMEZONE = 'Europe/Lisbon';

    public static function pendingSideForStage(?string $stage): ?string
    {
        return self::STAGE_TO_PENDING_SIDE[$stage] ?? null;
    }

    public static function isTerminalStage(?string $stage): bool
    {
        return in_array($stage, self::TERMINAL_STAGES, true);
    }

    public static function isCompletedStage(?string $stage): bool
    {
        return in_array($stage, self::COMPLETED_STAGES, true);
    }

    /** As 12 opções do cartão de etapa, pela ordem do XD. */
    public static function allStages(): array
    {
        return array_merge(self::STAGES, self::TERMINAL_STAGES);
    }

    /**
     * Etapas que exigem o portão F2 (RGPD + contrato): as do funil depois de
     * «Angariação do Imóvel». Fechar o processo (terminais) nunca exige.
     */
    public static function stagesBehindGate(): array
    {
        $gateIndex = array_search(self::GATE_STAGE, self::STAGES, true);

        return array_values(array_slice(self::STAGES, $gateIndex + 1));
    }

    public static function stageRequiresGate(?string $stage): bool
    {
        return in_array($stage, self::stagesBehindGate(), true);
    }

    protected static function booted(): void
    {
        // LF-100389 — a conversa WhatsApp da equipa vai com o processo (sem FK:
        // a tabela é polimórfica).
        static::deleted(function (RealEstateProcess $process) {
            \App\Services\TeamWhatsApp\TeamWhatsApp::forgetSubject(\App\Services\TeamWhatsApp\TeamWhatsApp::SUBJECT_REAL_ESTATE, (int) $process->id);
        });

        static::saving(function (RealEstateProcess $process) {
            // Mesma regra do crédito: a etapa arrasta o lado da pendência,
            // excepto quando alguém o fixou à mão.
            if ($process->isDirty('stage') && ! $process->pending_side_manual) {
                $side = self::pendingSideForStage($process->stage);
                if ($side !== null) {
                    $process->pending_side = $side;
                }
            }

            if (! $process->pending_side) {
                $process->pending_side = self::pendingSideForStage($process->stage) ?? 'C';
            }

            if (! $process->number) {
                $process->number = self::generateNumber();
            }

            if (! $process->issued_at) {
                $process->issued_at = now();
            }

            if (! $process->business_sector_id) {
                $process->business_sector_id = BusinessSector::where('slug', self::SECTOR_SLUG)->value('id');
            }
        });
    }

    /**
     * LFI.MM.NNN — o padrão que o card pede, decalcado do LFS.MM.NNN histórico
     * do crédito: prefixo fixo, mês corrente a dois dígitos, sequência do mês a
     * três. Dentro de uma transação a leitura do máximo é bloqueada; fora dela
     * uma colisão é apanhada pelo índice único e repetida em performInsert().
     */
    public static function generateNumber(?Carbon $when = null): string
    {
        $when = $when ?: now();
        $prefix = 'LFI.' . $when->format('m') . '.';

        $query = self::where('number', 'like', $prefix . '%')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '.', -1) AS UNSIGNED) DESC");

        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        $last = $query->value('number');
        $lastSeq = $last ? (int) Str::afterLast($last, '.') : 0;

        return $prefix . str_pad((string) ($lastSeq + 1), 3, '0', STR_PAD_LEFT);
    }

    private const NUMBER_COLLISION_RETRIES = 3;

    protected function performInsert(Builder $query)
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return parent::performInsert($query);
            } catch (\Illuminate\Database\QueryException $e) {
                $isCollision = (string) ($e->errorInfo[1] ?? '') === '1062'
                    && str_contains($e->getMessage(), 'real_estate_processes_number_unique');
                if ($attempt >= self::NUMBER_COLLISION_RETRIES || ! $isCollision) {
                    throw $e;
                }
                $this->number = self::generateNumber();
                $this->exists = false;
            }
        }
    }

    // ------------------------------------------------------------------ relações

    public function businessSector(): BelongsTo
    {
        return $this->belongsTo(BusinessSector::class);
    }

    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id');
    }

    public function listingContractDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'listing_contract_document_id');
    }

    /**
     * The prepared contract the owner downloads, signs and returns — not the
     * signed one. The agency drafts it; the owner only signs.
     */
    public function listingContractDraftDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'listing_contract_draft_document_id');
    }

    public function listingContractRegistrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'listing_contract_registered_by');
    }

    public function stageHistories(): HasMany
    {
        return $this->hasMany(RealEstateProcessStageHistory::class)->orderByDesc('id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(RealEstateProcessNote::class)->orderByDesc('id');
    }

    public function reminderLogs(): HasMany
    {
        return $this->hasMany(RealEstateReminderLog::class)->orderByDesc('sent_at');
    }

    public function rgpdConsents(): HasMany
    {
        return $this->hasMany(RealEstateRgpdConsent::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'real_estate_process_id');
    }

    /** Os ficheiros carregados para as linhas da checklist do imóvel (LF-100242). */
    public function propertyDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'real_estate_process_id')
            ->whereNotNull('property_required_document_id');
    }

    /** Os documentos dos intervenientes (LF-1482): identificação, Ficha BCFT, outros. */
    public function clientDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'real_estate_process_id')
            ->whereIn('document_type', array_values(self::CLIENT_DOCUMENT_TYPES));
    }

    /** O tipo (identity/bcft/other) de um `document_type`, ou null se não for um documento de cliente. */
    public static function clientDocumentKind(?string $documentType): ?string
    {
        $kind = array_search($documentType, self::CLIENT_DOCUMENT_TYPES, true);

        return $kind === false ? null : $kind;
    }

    /** O material de marketing carregado no processo (flyers, plantas comerciais, vídeos). */
    public function marketingDocuments(): HasMany
    {
        return $this->hasMany(Document::class, 'real_estate_process_id')
            ->where('document_type', self::MARKETING_DOCUMENT_TYPE);
    }

    public function marketingTextAuthor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'marketing_listing_text_updated_by');
    }

    // ------------------------------------------------------------------- scopes

    /**
     * Quem vê o quê (decisão 06/09, igual ao crédito): consultor/agente só os
     * seus; papéis de estrutura a sua estrutura (getTeamViewScope); direção e o
     * Gestor(a) de Imobiliário tudo. Os restantes papéis não veem nada — o
     * controlador já os travou com 403 antes de chegar aqui.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasAnyRole(self::SEE_ALL_ROLES)) {
            return $query;
        }

        if ($user->hasAnyRole(self::OWN_ONLY_ROLES)) {
            return $query->where(function ($q) use ($user) {
                $q->where('creator_id', $user->id)->orWhere('assigned_user_id', $user->id);
            });
        }

        if ($user->hasAnyRole(self::STRUCTURE_ROLES)) {
            // LF-100264: listas e detalhe são VER — a equipa de ver. Mexer no
            // processo continua no canEdit() do controlador (getTeamMembers).
            $ids = $user->getTeamViewScope()->pluck('id')->push($user->id)->unique()->all();

            return $query->where(function ($q) use ($ids) {
                $q->whereIn('creator_id', $ids)->orWhereIn('assigned_user_id', $ids);
            });
        }

        return $query->whereRaw('1 = 0');
    }

    /** Vê e gere o módulo todo. */
    public const SEE_ALL_ROLES = ['RealEstateManager', 'CEO', 'SuperAdmin', 'OperationsDirector', 'FinancialDirector'];

    /** Só os seus. O RealEstateAgent (papel já existente) conta como consultor. */
    public const OWN_ONLY_ROLES = ['Consultant', 'RealEstateAgent', 'AdministrativeCoordinator'];

    /** A sua estrutura (User::getTeamMembers). */
    public const STRUCTURE_ROLES = ['TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator'];

    /** Quem pode fechar um processo (etapas terminais e Escriturado). */
    public const CLOSE_ROLES = ['RealEstateManager', 'CEO', 'SuperAdmin'];

    public static function allowedRoles(): array
    {
        return array_merge(self::SEE_ALL_ROLES, self::OWN_ONLY_ROLES, self::STRUCTURE_ROLES);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotIn('stage', self::COMPLETED_STAGES);
    }

    // ------------------------------------------------------------------ estado

    public function isCompleted(): bool
    {
        return self::isCompletedStage($this->stage);
    }

    /**
     * O lado a MOSTRAR — a mesma derivação do crédito (Proposal::effectivePendingSide):
     * automático segue a etapa; manual ou terminal devolve a coluna.
     */
    public function effectivePendingSide(): ?string
    {
        if (! $this->pending_side_manual) {
            if ($this->stage === self::GATE_STAGE) {
                return $this->listingContractPendingSide();
            }

            // Same idea inside «Requisição de Documentos»: the ball is the
            // owner's while he still owes documents, and the consultant's when
            // everything missing is waiting for validation.
            if ($this->stage === RealEstatePropertyDocsRequest::STAGE) {
                return $this->propertyDocumentsPendingSide();
            }

            $auto = self::pendingSideForStage($this->stage);
            if ($auto !== null) {
                return $auto;
            }
        }

        return $this->pending_side;
    }

    /**
     * Who holds the ball inside «Angariação do Imóvel». A per-stage map cannot
     * answer this: since the contract became something we send and get back,
     * the ball changes hands three times within this one stage.
     *
     *   RGPD not signed (manual move)   → owner if asked, else C
     *   RGPD signed, nothing sent yet   → C             (prepare the contract)
     *   request out, not returned yet   → Proprietário  (sign and return it)
     *   returned, not validated yet     → C             (validate it)
     *
     * Before, the map said «Proprietário» throughout — while the consultant
     * still had to prepare the contract, the page named the owner, and the
     * reminders card beside it said the ball was NOT with the owner.
     *
     * Only the automatic side: a side pinned by hand still wins.
     */
    private function listingContractPendingSide(): string
    {
        // The auto-advance never leaves a process here unsigned, but a manual
        // move can (this stage is not behind the gate). Then the RGPD comes
        // first: with a request out, the owner has to sign it; without one,
        // the consultant has to send it. Measured — the reminder tests park a
        // process here with a pending RGPD, and the owner must get reminded.
        if (! $this->rgpdSigned()) {
            return $this->hasPendingRgpdRequest() ? 'Proprietário' : 'C';
        }

        $request = RealEstateListingContractRequest::activeFor($this);

        $inOwnersHands = $request
            && $request->sent_at !== null
            && $request->document_id === null;

        return $inOwnersHands ? 'Proprietário' : 'C';
    }

    /** O consentimento que conta: o mais recente não substituído. */
    /**
     * LF-100646 — o email do proprietário foi corrigido: os links já entregues
     * ficaram na caixa antiga. Roda-se o token em vez de substituir o pedido: um
     * contrato recebido e por validar continua no mesmo pedido, e o próximo
     * envio leva o link novo. O CPCV só se ia para o proprietário (pode ser do
     * comprador); o RGPD por assinar já é substituído por quem chama.
     *
     * Um consentimento assinado não se pode reenviar, por isso o link de retirada
     * novo vai para o endereço novo, depois do commit. Quem chama detém o lock
     * do processo e a transação; devolve o consentimento a notificar.
     */
    public function rotateOwnerLinks(?string $previousEmail): ?RealEstateRgpdConsent
    {
        $rotate = fn ($query, string $model) => $query->orderBy('id')->get()
            ->each(fn ($row) => $row->update(['token' => $model::generateUniqueToken()]));
        $open = fn (string $model) => $model::where('real_estate_process_id', $this->id)->whereNull('superseded_at');

        $rotate($open(RealEstateListingContractRequest::class)->whereNull('validated_at'), RealEstateListingContractRequest::class);
        $rotate($open(RealEstatePropertyDocsRequest::class), RealEstatePropertyDocsRequest::class);
        $rotate($open(RealEstateOfferChoiceRequest::class), RealEstateOfferChoiceRequest::class);
        $signed = $rotate($open(RealEstateRgpdConsent::class)->whereNotNull('signed_at')->whereNull('rejected_at'), RealEstateRgpdConsent::class);

        if (filled($previousEmail)) {
            $rotate(
                $open(RealEstateCpcvSignatureRequest::class)->whereNull('validated_at')->whereRaw('LOWER(TRIM(recipient_email)) = ?', [mb_strtolower(trim($previousEmail))]),
                RealEstateCpcvSignatureRequest::class
            );
        }

        $consent = $signed->last();
        if (! $consent || \App\Http\Controllers\RealEstateRgpdConsentController::withdrawnAt($consent) !== null) {
            return null;
        }

        return $consent;
    }

    public function activeRgpdConsent(): ?RealEstateRgpdConsent
    {
        return $this->rgpdConsents()->whereNull('superseded_at')->latest('id')->first();
    }

    public function rgpdSigned(): bool
    {
        return $this->rgpdConsents()
            ->whereNull('superseded_at')
            ->whereNotNull('signed_at')
            ->whereNull('rejected_at')
            ->exists();
    }

    /** Labels of the contract terms still empty, in CONTRACT_TERM_LABELS order. */
    public function missingListingContractTerms(): array
    {
        $missing = [];
        foreach (self::CONTRACT_TERM_LABELS as $field => $label) {
            $value = $this->{$field};
            $filled = $field === 'listing_contract_type'
                ? in_array($value, self::CONTRACT_TYPES, true)
                : $value !== null && $value !== '';
            if (! $filled) {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    public function hasListingContract(): bool
    {
        return $this->listing_contract_document_id !== null
            && in_array($this->listing_contract_type, self::CONTRACT_TYPES, true);
    }

    /**
     * Porque é que o processo não pode passar de «Angariação do Imóvel» —
     * null quando pode. A mesma frase serve o 422 do servidor e o tooltip.
     */
    /**
     * O que falta para o portão abrir, em sintagma nominal
     * («o consentimento RGPD assinado pelo proprietário»), ou null.
     *
     * UMA COISA DE CADA VEZ, e por esta ordem. O consentimento e o contrato
     * não são um par de condições simultâneas: é o consentimento que nos
     * autoriza a tratar os dados do proprietário, e pedir-lhe o contrato é
     * tratá-los. Enquanto ele não assinar, o contrato não está «em falta» —
     * ainda não é altura de o pedir, e dizer que falta era dar como pendente
     * uma coisa sobre a qual não há nada a fazer.
     *
     * O portão continua a exigir OS DOIS para se passar de GATE_STAGE: o que
     * muda é o que se diz a quem está a meio, não o que se permite.
     *
     * **É um sintagma e não uma frase de propósito.** Quem precisa de explicar
     * um bloqueio — o avanço de etapa, o marketing, as campanhas, os flyers —
     * escreve a SUA frase e encaixa isto. Antes, os cartões de campanhas e de
     * flyers colavam a frase inteira do avanço de etapa à sua, e o utilizador
     * lia «O processo não pode avançar para além de «Angariação do Imóvel»
     * sem o consentimento RGPD assinado pelo proprietário. As campanhas abrem
     * quando isso estiver tratado.» — duas metades sobre assuntos diferentes,
     * gramaticais e sem ninguém a tê-las escrito juntas. Reutilizar a REGRA é
     * o que se quer; reutilizar a PROSA foi o erro.
     */
    public function gateMissingItem(): ?string
    {
        if (! $this->rgpdSigned()) {
            return 'o consentimento RGPD assinado pelo proprietário';
        }

        if (! $this->hasListingContract()) {
            return 'o contrato de angariação assinado';
        }

        return null;
    }

    /**
     * Porque é que o processo não passa de «Angariação do Imóvel» — a frase do
     * cartão de etapa. Null quando passa.
     */
    public function gateBlockReason(): ?string
    {
        $missing = $this->gateMissingItem();

        return $missing === null
            ? null
            : 'O processo não pode avançar para além de «' . self::GATE_STAGE . '» sem ' . $missing . '.';
    }

    /**
     * Why offers can't be taken yet, or null when they can. Offers open with the
     * listing: before «Anúncio do Imóvel» a public link would only show the buyer
     * «já não recebe propostas», and a manual offer would reach the owner before
     * the property is on the market (Ricardo, 28/09/2026). Terminal stages keep
     * the old rule (gate only).
     */
    public function offersBlockReason(): ?string
    {
        // The stage first: reaching «Anúncio do Imóvel» already requires the
        // gate, so before it this is the one sentence that is true in full —
        // «abrem depois do RGPD» read as if the RGPD alone would open them.
        $current = array_search($this->stage, self::STAGES, true);
        $advertising = array_search(self::ADVERTISING_STAGE, self::STAGES, true);

        if ($current !== false && $current < $advertising) {
            return 'As propostas de compra só abrem quando o processo chegar a «' . self::ADVERTISING_STAGE . '».';
        }

        if ($reason = $this->gateBlockReason()) {
            return $reason . ' As propostas de compra abrem depois disso.';
        }

        return null;
    }

    /**
     * Data/hora (Lisboa) do próximo lembrete automático ao proprietário, ou
     * null quando não há lembrete a sair: processo fechado, lembretes
     * desligados, pendência do lado da L&F/consultor ou proprietário sem email.
     */
    public function nextReminderAt(?Carbon $now = null): ?Carbon
    {
        if (! $this->ownerRemindersDue()) {
            return null;
        }

        $now = ($now ?: now())->copy()->setTimezone(self::OFFICE_TIMEZONE);
        [$h, $m] = array_map('intval', explode(':', $this->reminder_time ?: self::DEFAULT_REMINDER_TIME) + [0, 0]);

        $candidate = $now->copy()->setTime($h, $m, 0);
        $sentToday = ($this->last_reminder_sent_on
            && $this->last_reminder_sent_on->toDateString() === $now->toDateString())
            || $this->ownerRequestSentOn($now);

        if ($sentToday || $candidate->lte($now)) {
            $candidate->addDay();
        }

        return $candidate;
    }

    /**
     * Há motivo para lembrar o proprietário todos os dias? Só quando há algo
     * que ele possa de facto fazer (ownerPendingItems) e depois de lhe ter sido
     * pedido o RGPD pelo menos uma vez: um lembrete diário antes de qualquer
     * pedido seria um email a alguém a quem ainda nada foi pedido (M3).
     */
    public function ownerRemindersDue(): bool
    {
        return $this->reminders_enabled
            && ! $this->isCompleted()
            && $this->effectivePendingSide() === 'Proprietário'
            && filter_var($this->owner_email, FILTER_VALIDATE_EMAIL) !== false
            && $this->rgpdRequested()
            && $this->ownerPendingItems() !== [];
    }

    /**
     * Whether the owner already got a request email for this process on that
     * (Lisbon) day: the RGPD consent, the listing contract or the property
     * documents, first send or resend. The daily reminder then has nothing to
     * add — sending it minutes after the request is two emails for one ask —
     * so it skips that day and picks up again the next one.
     */
    public function ownerRequestSentOn(Carbon $day): bool
    {
        $appTz = config('app.timezone');
        $start = $day->copy()->setTimezone(self::OFFICE_TIMEZONE)->startOfDay()->setTimezone($appTz);
        $end = $day->copy()->setTimezone(self::OFFICE_TIMEZONE)->endOfDay()->setTimezone($appTz);

        return $this->rgpdConsents()->whereBetween('sent_at', [$start, $end])->exists()
            || RealEstateListingContractRequest::where('real_estate_process_id', $this->id)->whereBetween('sent_at', [$start, $end])->exists()
            || RealEstatePropertyDocsRequest::where('real_estate_process_id', $this->id)->whereBetween('sent_at', [$start, $end])->exists();
    }

    /** O RGPD já foi assinado ou, pelo menos, pedido (email saiu) alguma vez. */
    public function rgpdRequested(): bool
    {
        return $this->rgpdSigned()
            || $this->rgpdConsents()->whereNotNull('sent_at')->exists();
    }

    /** Há um pedido RGPD pendente que o proprietário pode assinar (link válido). */
    public function hasPendingRgpdRequest(): bool
    {
        return $this->rgpdConsents()
            ->whereNull('superseded_at')
            ->whereNull('signed_at')
            ->whereNull('rejected_at')
            ->whereNotNull('sent_at')
            ->exists();
    }

    /** O que o proprietário tem em mãos — as linhas do email de lembrete. */
    public function ownerPendingItems(): array
    {
        $items = [];
        // Só se lembra de assinar o que foi pedido: sem pedido enviado não há
        // link para assinar e a linha seria um beco sem saída.
        if (! $this->rgpdSigned() && $this->hasPendingRgpdRequest()) {
            $items[] = 'Assinar o consentimento para o tratamento dos dados (RGPD).';
        }
        // The same rule as the RGPD line above: only remind him of what was
        // actually asked. The contract is only in his hands once a request went
        // out (which itself needs the signed RGPD and a prepared contract), and
        // only until he sends it back — after that it waits for the consultant.
        // Before the request, the reminder was asking him to sign and return a
        // contract nobody had given him, with no link to do it.
        $contractRequest = RealEstateListingContractRequest::activeFor($this);
        $contractInHisHands = $contractRequest
            && $contractRequest->sent_at !== null
            && $contractRequest->document_id === null;
        if ($this->rgpdSigned() && ! $this->hasListingContract() && $contractInHisHands) {
            $items[] = 'Assinar e devolver o contrato de angariação do imóvel.';
        }
        // By name, not «os documentos pedidos pelo consultor»: that line told
        // the owner every day that something was missing without saying what
        // (Ricardo, 23/09/2026).
        if ($this->stage === RealEstatePropertyDocsRequest::STAGE) {
            $owed = $this->propertyDocumentsOwedByOwner();
            $missing = array_column(array_filter($owed, fn ($d) => $d['rejected_note'] === null && ! $d['draft']), 'title');
            if ($missing) {
                $items[] = 'Enviar os documentos do imóvel em falta: ' . implode(', ', $missing) . '.';
            }
            if (array_filter($owed, fn ($d) => $d['draft'])) {
                $items[] = 'Submeter os documentos que já carregaste.';
            }
            foreach (array_filter($owed, fn ($d) => $d['rejected_note'] !== null) as $rejected) {
                $items[] = 'Voltar a enviar «' . $rejected['title'] . '» — ' . $rejected['rejected_note'];
            }
        }
        if ($this->stage === 'Propostas Recebidas') {
            $items[] = 'Analisar as propostas recebidas e dar resposta ao consultor.';
        }

        return $items;
    }

    /** Consultor responsável: o atribuído, senão quem criou. */
    public function responsibleConsultant(): ?User
    {
        return $this->assignee ?? $this->creator;
    }

    /**
     * Who is told when the owner acts (LF-100383, Ricardo 28/09/2026): the
     * consultant the card shows — assigned, else who created the process —
     * and the CEO when neither exists any more, so the notice never goes to
     * nobody. Read by EmailNotificationService as the type's
     * `user_related_field` (same pattern as Proposal::structure_ddj_id).
     */
    public function getResponsibleConsultantIdAttribute(): ?int
    {
        return $this->responsibleConsultant()?->id
            ?? User::role('CEO')->orderBy('id')->value('id');
    }

    // ------------------------------------------- documentos do imóvel (F3)

    /** `documents.document_type` do material de marketing do imóvel. */
    public const MARKETING_DOCUMENT_TYPE = 'real_estate_marketing';

    /** `documents.document_type` de um documento da checklist do imóvel. */
    public const PROPERTY_DOCUMENT_TYPE = 'property_document';

    // ------------------------- documentos dos intervenientes (LF-1482, inc. 1)

    /**
     * `documents.document_type` dos documentos dos clientes do processo: o
     * documento de identificação e a Ficha de Identificação de Interveniente
     * (BCFT, Lei 83/2017, modelo do IMPIC), por interveniente, e «Outro».
     * Dados pessoais: guardados cifrados (DocumentStorageService::
     * storeEncryptedPersonalFile), `is_sensitive`, nunca com `house_id` (que os
     * abriria pelo ramo dos documentos da casa). O interveniente fica em
     * `documents.category`.
     */
    public const CLIENT_DOCUMENT_TYPES = [
        'identity' => 'real_estate_identity_document',
        'bcft' => 'real_estate_bcft_form',
        'other' => 'real_estate_client_document',
    ];

    public const CLIENT_DOCUMENT_KIND_LABELS = [
        'identity' => 'Documento de identificação',
        'bcft' => 'Ficha BCFT / Identificação de Interveniente (IMPIC)',
        'other' => 'Outro',
    ];

    /** Os intervenientes de um processo de imobiliário (o card: comprador/vendedor/proprietário). */
    public const CLIENT_DOCUMENT_PARTIES = [
        'comprador' => 'Comprador',
        'vendedor' => 'Vendedor',
        'proprietario' => 'Proprietário',
    ];

    /** Os tipos que pedem o interveniente (são sempre de uma pessoa). */
    public const CLIENT_DOCUMENT_KINDS_WITH_PARTY = ['identity', 'bcft'];

    /**
     * O modelo oficial em branco, para descarregar e preencher à mão (o
     * preenchimento automático e a assinatura são o incremento 2, LF-1471).
     */
    public const BCFT_TEMPLATE_PATH = 'modelos/impic/ficha-identificacao-interveniente-pessoa-singular.pdf';

    /** Origens possíveis do texto do anúncio (Margarida, 09/09). */
    public const LISTING_TEXT_SOURCES = ['mida', 'consultor'];

    public const LISTING_TEXT_SOURCE_LABELS = [
        'mida' => 'Escrito pela Mida',
        'consultor' => 'Escrito pelo consultor',
    ];

    /**
     * O imóvel do processo sem depender de quem o carregou.
     *
     * `preventLazyLoading` está ligado fora de produção, e estes caminhos
     * (avanço automático, checklist, texto do anúncio) correm tanto a partir do
     * detalhe — que faz eager load — como de endpoints que só têm o processo.
     * Uma query explícita quando a relação não está carregada é o idioma da
     * casa (ver Document::fieldLabel).
     */
    public function resolvedHouse(): ?House
    {
        if ($this->relationLoaded('house')) {
            return $this->house;
        }

        if (! $this->house_id) {
            return null;
        }

        // Memoizado: o detalhe pergunta por ele no anúncio, nos flyers e no
        // marketing, e sem isto eram três `find()` por render (B5 da revisão).
        // `false` distingue «ainda não procurei» de «procurei e não há».
        if ($this->resolvedHouse === false) {
            $this->resolvedHouse = House::find($this->house_id);
        }

        return $this->resolvedHouse;
    }

    /** @var House|null|false Cache de resolvedHouse(); false = por resolver. */
    private $resolvedHouse = false;

    /**
     * O processo TINHA imóvel e ele já não existe (apagado na Gestão de
     * Imóveis — soft delete).
     *
     * Distinguir isto de «nunca teve» não é preciosismo: sem a distinção, o
     * ecrã dizia «o processo não tem imóvel associado» sobre um processo que
     * teve, e os flyers afirmavam «Preço: 240.000 € → —» como se o preço
     * tivesse mudado. O imóvel desapareceu; não mudou de preço.
     */
    public function propertyMissing(): bool
    {
        return $this->house_id !== null && $this->resolvedHouse() === null;
    }

    /**
     * A checklist deste processo, já com o estado de cada linha: a lista que se
     * aplica ao tipo de imóvel (PropertyRequiredDocument::forProperty) cruzada
     * com os ficheiros já carregados.
     *
     * Uma consulta para a lista e uma para os ficheiros — nunca uma por linha.
     *
     * **Several files per row (LF-100383, as in credit).** A row lists every
     * file sent for it — the team's (approved on upload) and the owner's
     * (draft → submitted → approved/rejected). Nothing replaces anything.
     *
     * **O que já foi entregue nunca desaparece (M1).** A lista que se aplica ao
     * processo pode mudar por baixo dele — basta alguém criar no backoffice uma
     * lista própria para o tipo do imóvel, ou mudar o tipo do imóvel — e as
     * linhas novas têm ids novos. Por isso o cruzamento é em dois tempos:
     *
     *  1. **por id** — o caso normal;
     *  2. **por título** — os ficheiros entregues para «Caderneta Predial» numa
     *     lista antiga juntam-se à «Caderneta Predial» da lista nova. A linha
     *     mostra de onde vieram (`delivered_under`).
     *
     * INVARIANTE: um ficheiro está NO MÁXIMO numa linha. A fila de órfãos de um
     * título é consumida pela primeira linha com esse título (H2): duas linhas
     * iguais são um erro de configuração, nunca dois «entregues» com o mesmo
     * ficheiro.
     *
     * O que sobra — entregue e sem correspondência na lista atual — vem no fim,
     * uma linha por ficheiro, com `applies_now = false` e `is_required = false`.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    public function propertyDocumentChecklist()
    {
        $required = PropertyRequiredDocument::forProperty($this->resolvedHouse());

        $uploads = $this->propertyDocuments()
            ->with(['creator', 'propertyRequiredDocument'])
            ->orderByDesc('id')
            ->get();

        $currentIds = $required->pluck('id')->all();
        $returnedAt = $this->property_docs_returned_at;

        $byRequiredId = [];
        $byTitle = [];

        foreach ($uploads as $doc) {
            $requiredId = (int) $doc->property_required_document_id;

            if (in_array($requiredId, $currentIds, true)) {
                $byRequiredId[$requiredId][] = $doc;
                continue;
            }

            // Órfão: a linha por que foi entregue já não faz parte desta lista.
            $byTitle[PropertyRequiredDocument::titleKey($doc->propertyRequiredDocument?->title)][] = $doc;
        }

        $rows = $required->map(function (PropertyRequiredDocument $item) use (&$byRequiredId, &$byTitle, $returnedAt) {
            $files = $byRequiredId[(int) $item->id] ?? [];
            $deliveredUnder = null;
            $key = PropertyRequiredDocument::titleKey($item->title);

            if (! empty($byTitle[$key])) {
                // Consumed here, so a second row with the same title gets none.
                $orphans = $byTitle[$key];
                unset($byTitle[$key]);
                $deliveredUnder = $orphans[0]->propertyRequiredDocument?->property_type;
                $files = collect($files)->concat($orphans)->sortByDesc('id')->values()->all();
            }

            return self::checklistRow($item->id, $item->title, $item->subtitle, (bool) $item->is_required, true, $files, $deliveredUnder, null, $returnedAt);
        })->values();

        // O que sobrou nas filas dos órfãos: entregue, já não pedido. Visível e
        // descarregável, fora da contagem. Se o título for quase igual ao de uma
        // linha por aprovar, o ecrã assinala-o — de propósito NÃO se cruzam.
        $unapprovedLoose = $rows
            ->filter(fn (array $row) => $row['applies_now'] && $row['document'] === null)
            ->mapWithKeys(fn (array $row) => [PropertyRequiredDocument::looseTitleKey($row['title']) => $row['title']]);

        $extras = collect($byTitle)
            ->flatten()
            ->map(function (Document $d) use ($unapprovedLoose, $returnedAt) {
                $title = $d->propertyRequiredDocument?->title ?? 'Documento entregue';
                $nearMatch = $unapprovedLoose->get(PropertyRequiredDocument::looseTitleKey($title));

                return self::checklistRow(
                    $d->property_required_document_id,
                    $title,
                    'Entregue pelo proprietário. Já não faz parte da checklist deste imóvel.',
                    false,
                    false,
                    [$d],
                    $d->propertyRequiredDocument?->property_type,
                    $nearMatch !== $title ? $nearMatch : null,
                    $returnedAt
                );
            })
            ->values();

        return $rows->concat($extras)->values();
    }

    /**
     * Uma linha da checklist, na forma que o ecrã recebe.
     *
     * @param  array<int, Document>  $files  newest first
     */
    private static function checklistRow(
        $id,
        string $title,
        ?string $subtitle,
        bool $isRequired,
        bool $appliesNow,
        array $files,
        ?string $deliveredUnder,
        ?string $nearMatchTitle = null,
        $returnedAt = null
    ): array {
        $isOwner = fn (Document $d) => $d->created_by === null;
        $status = fn (Document $d) => $d->review_status ?: 'pending';

        $approved = collect($files)->first(fn (Document $d) => $status($d) === 'approved');
        $ownerFiles = collect($files)->filter($isOwner);
        $pending = $ownerFiles->filter(fn (Document $d) => $d->submitted_at !== null && $status($d) === 'pending');
        $drafts = $ownerFiles->filter(fn (Document $d) => $d->submitted_at === null && $status($d) === 'pending');
        $rejected = $ownerFiles->filter(fn (Document $d) => $status($d) === 'rejected');
        // A rejection blocks «Concluir e aprovar» only until it has been sent
        // back to the owner: after «Devolver» the row is simply missing again.
        // (In credit a rejected file the client leaves behind returns the
        // documentation a second time — not repeated here.)
        $rejectedOpen = $rejected->filter(fn (Document $d) => $returnedAt === null
            || ($d->reviewed_at !== null && \Illuminate\Support\Carbon::parse($d->reviewed_at)->gt($returnedAt)));
        // A row already accepted stays accepted: an extra file the owner added
        // and the consultant turned down is informative only — it neither
        // forces «Devolver» nor blocks «Concluir», and is not in the email
        // (Ricardo, 28/09/2026).
        if ($approved !== null) {
            $rejectedOpen = collect();
        }
        $newestOwnerSubmitted = $ownerFiles->first(fn (Document $d) => $d->submitted_at !== null);

        return [
            'id' => $id,
            'title' => $title,
            'subtitle' => $subtitle,
            'is_required' => $isRequired,
            // false = entregue mas já não pedido nesta lista; não conta para a
            // checklist estar completa e o ecrã mostra-o à parte.
            'applies_now' => $appliesNow,
            'delivered_under' => $deliveredUnder,
            // Título de uma linha por aprovar que é quase igual a este (só
            // difere em acentos). Pista para quem olha, nunca um cruzamento.
            'near_match_title' => $nearMatchTitle,
            // The row counts once ONE file on it is approved (the team's, or an
            // owner file the consultant accepted). Kept as a single entry for
            // the readers that only ask «is this row delivered?».
            'document' => $approved ? self::checklistFile($approved) : null,
            'files' => collect($files)->map(fn (Document $d) => self::checklistFile($d))->values()->all(),
            'pending_count' => $pending->count(),
            'draft_count' => $drafts->count(),
            'rejected_open_count' => $rejectedOpen->count(),
            // The owner's latest word on this row was turned down AND sent back
            // to him: what he is asked to fix (email, reminder, his page). A
            // rejection not yet returned stays the consultant's — the owner is
            // only told on «Devolver ao proprietário», in one go.
            'rejected_note' => $approved === null && $newestOwnerSubmitted && $status($newestOwnerSubmitted) === 'rejected'
                && ! $rejectedOpen->contains($newestOwnerSubmitted)
                ? ($newestOwnerSubmitted->review_note ?: 'rejeitado pelo consultor.')
                : null,
        ];
    }

    private static function checklistFile(Document $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'status' => $d->review_status ?: 'pending',
            // false = the owner uploaded it but has not pressed «Submeter»
            // yet: a draft the consultant does not see (as in credit).
            'submitted' => $d->submitted_at !== null,
            'note' => $d->review_note,
            // Uploaded by the team: counts straight away, stays out of the
            // validation round, and the owner cannot remove it.
            'staff_upload' => $d->created_by !== null,
            'uploaded_by' => $d->creator?->name,
            'uploaded_at_formatted' => $d->created_at?->format('d-m-Y H:i:s'),
        ];
    }

    /**
     * What the owner still has to send: rows asked now, with no approved file
     * and nothing waiting for validation — missing, a draft not submitted, or
     * turned down (with the reason). Feeds the request email, the reminder and
     * the pending side.
     *
     * @return array<int, array{id: int, title: string, is_required: bool, draft: bool, rejected_note: ?string}>
     */
    public function propertyDocumentsOwedByOwner(): array
    {
        return $this->propertyDocumentChecklist()
            ->filter(fn (array $row) => $row['applies_now']
                && $row['document'] === null
                && $row['pending_count'] === 0
                // Turned down but not sent back yet: the consultant's move.
                && $row['rejected_open_count'] === 0)
            ->map(fn (array $row) => [
                'id' => (int) $row['id'],
                'title' => $row['title'],
                'is_required' => (bool) $row['is_required'],
                // Uploaded but not submitted: still his to do (press «Submeter»).
                'draft' => $row['draft_count'] > 0,
                'rejected_note' => $row['rejected_note'],
            ])
            ->values()
            ->all();
    }

    /** Owner files waiting for the consultant to approve or reject. */
    public function propertyDocumentsAwaitingReview(): int
    {
        return (int) $this->propertyDocumentChecklist()
            ->where('applies_now', true)
            ->sum('pending_count');
    }

    private function propertyDocumentsPendingSide(): string
    {
        $ready = $this->propertyDocumentsValidationSummary()['ready'];

        // Turned down but not sent back yet: the owner does not know — the
        // consultant has to press «Devolver».
        if ($ready === 'return') {
            return 'C';
        }

        if (collect($this->propertyDocumentsOwedByOwner())->contains('is_required', true)) {
            return 'Proprietário';
        }

        return $this->propertyDocumentsAwaitingReview() > 0 || $ready === 'approve' ? 'C' : 'Proprietário';
    }

    /**
     * Where the documents round stands, for the closing button (as credit's
     * Proposal::fundingValidationSummary):
     *
     *  - `return`  — at least one owner file turned down and not yet sent back:
     *                «Devolver ao proprietário» (even with others still pending);
     *  - `approve` — nothing pending, nothing turned down, every required row
     *                with an approved file: «Concluir e aprovar»;
     *  - null      — not ready (pending files, required rows missing), or the
     *                round is already approved.
     *
     * An empty list never approves: a checklist nobody seeded must not push
     * every process to marketing.
     *
     * @return array{pending: int, rejected: int, missing_required: int, ready: ?string, approved: bool}
     */
    public function propertyDocumentsValidationSummary(): array
    {
        $rows = $this->propertyDocumentChecklist()->where('applies_now', true);

        $pending = (int) $rows->sum('pending_count');
        $rejected = (int) $rows->sum('rejected_open_count');
        $missing = $rows->where('is_required', true)->filter(fn (array $row) => $row['document'] === null)->count();
        $approved = $this->property_docs_approved_at !== null;

        $ready = null;
        if (! $approved && $rows->isNotEmpty()) {
            if ($rejected > 0) {
                $ready = 'return';
            } elseif ($pending === 0 && $missing === 0) {
                $ready = 'approve';
            }
        }

        return [
            'pending' => $pending,
            'rejected' => $rejected,
            'missing_required' => $missing,
            'ready' => $ready,
            'approved' => $approved,
        ];
    }

    /**
     * Sent back and the owner has not submitted anything since: the one rule
     * both the owner's page (the note on top) and the consultant's card (the
     * «Devolvidos ao proprietário» banner) read. Once he submits again the
     * devolution is answered and neither shows it.
     */
    public function propertyDocumentsReturnOpen(): bool
    {
        if ($this->property_docs_returned_at === null || $this->property_docs_approved_at !== null) {
            return false;
        }

        $lastSubmitted = $this->propertyDocuments()->whereNull('created_by')->max('submitted_at');

        return $lastSubmitted === null
            || \Illuminate\Support\Carbon::parse($lastSubmitted)->lte($this->property_docs_returned_at);
    }

    /**
     * Os documentos do imóvel estão concluídos? Only once someone pressed
     * «Concluir e aprovar» (LF-100383) — the last approval no longer does it on
     * its own. É este o acontecimento que leva o processo ao marketing.
     */
    public function propertyDocumentsComplete(): bool
    {
        return $this->property_docs_approved_at !== null;
    }

    /**
     * «Concluir e aprovar» only from the documents stage on, after the owner
     * was sent the link — he always goes through it (Ricardo, 28/09/2026).
     * Later stages stay allowed: a round reopened in «Marketing do Imóvel» by
     * removing the only approved file is closed again there. One rule for the
     * server and for the card's button.
     */
    public function canConcludePropertyDocuments(): bool
    {
        $at = array_search($this->stage, self::STAGES, true);

        return $at !== false
            && $at >= array_search(RealEstatePropertyDocsRequest::STAGE, self::STAGES, true)
            && RealEstatePropertyDocsRequest::activeFor($this)?->sent_at !== null;
    }

    /** Quantas linhas obrigatórias ainda não têm ficheiro aprovado. */
    public function propertyDocumentsMissingCount(): int
    {
        return $this->propertyDocumentChecklist()
            ->where('applies_now', true)
            ->where('is_required', true)
            ->filter(fn (array $row) => $row['document'] === null)
            ->count();
    }

    // ------------------------------------ anúncio, campanhas e flyers (F4)

    public function campaigns(): HasMany
    {
        return $this->hasMany(RealEstateCampaign::class)->orderByDesc('id');
    }

    public function flyers(): HasMany
    {
        return $this->hasMany(RealEstateFlyer::class)->orderByDesc('id');
    }

    /** LF-100460 — as publicações para redes sociais (imagem + legenda). */
    public function socialPosts(): HasMany
    {
        return $this->hasMany(RealEstateSocialPost::class)->orderByDesc('id');
    }

    /**
     * Quando é que o processo entrou na etapa de anúncio, da última vez.
     *
     * Lido do **histórico de etapas**, não de uma coluna `publicado_em`: o
     * histórico é o registo do que aconteceu e não pode discordar da etapa
     * actual, enquanto uma coluna paralela pode (e, pela experiência da F3,
     * acaba por discordar). Null quando nunca lá entrou.
     */
    public function advertisingStartedAt(): ?Carbon
    {
        if (! $this->advertises()) {
            return null;
        }

        // Do mais recente para trás, enquanto as etapas forem anunciadas: a
        // que interessa é a ENTRADA nessa corrida, não a última mudança dentro
        // dela — passar de «Anúncio do Imóvel» para «Propostas Recebidas» não
        // é uma publicação nova.
        $row = $this->stageHistories()
            ->reorder('id', 'desc')
            ->get()
            ->takeWhile(fn ($h) => self::stageAdvertises($h->to_stage))
            ->last();

        return $row?->created_at;
    }

    // ------------------ propostas, CPCV e análise de crédito (F5, LF-100244)

    public function offers(): HasMany
    {
        return $this->hasMany(RealEstateOffer::class)->orderByDesc('id');
    }

    public function offerLinks(): HasMany
    {
        return $this->hasMany(RealEstateOfferLink::class)->orderByDesc('id');
    }

    public function offerChoiceRequests(): HasMany
    {
        return $this->hasMany(RealEstateOfferChoiceRequest::class)->orderByDesc('id');
    }

    public function cpcv(): HasOne
    {
        return $this->hasOne(RealEstateCpcv::class);
    }

    public function creditProposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class, 'credit_proposal_id');
    }

    /**
     * Offers have reached the owner by email since the process last entered
     * «Anúncio do Imóvel» — the event that moves it to «Propostas Recebidas»
     * (LF-100385). A request whose email did not leave keeps `sent_at` null and
     * does not count. Neither does one from before a move back to «Anúncio»:
     * the old request stays open, and counting it would push the process
     * forward again (and restart the owner's reminders) with no new offers.
     */
    public function offersSentToOwner(): bool
    {
        $since = $this->stageHistories()
            ->reorder('id', 'desc')
            ->where('to_stage', self::ADVERTISING_STAGE)
            ->value('created_at');

        return $this->offerChoiceRequests()
            ->whereNotNull('sent_at')
            ->when($since, fn ($q) => $q->where('sent_at', '>=', $since))
            ->exists();
    }

    /**
     * The buyer's credit is handled by us and its credit process exists — the
     * event that moves «CPCV» to «Processo em Análise de Crédito» (LF-100385).
     */
    public function creditHandedOffInternally(): bool
    {
        return $this->credit_mode === self::CREDIT_MODE_INTERNAL
            && $this->credit_proposal_id !== null
            && $this->creditProposal()->exists();
    }

    public function creditOffer(): BelongsTo
    {
        return $this->belongsTo(RealEstateOffer::class, 'credit_offer_id');
    }

    public function creditHandoffBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credit_handoff_by');
    }

    public function creditApprovalDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'credit_approval_document_id');
    }

    /** As duas vias da Q7: análise nossa ou crédito trazido de fora. */
    public const CREDIT_MODE_INTERNAL = 'interna';

    public const CREDIT_MODE_EXTERNAL = 'externa';

    public const CREDIT_MODES = [self::CREDIT_MODE_INTERNAL, self::CREDIT_MODE_EXTERNAL];

    public const CREDIT_MODE_LABELS = [
        self::CREDIT_MODE_INTERNAL => 'Análise de crédito connosco',
        self::CREDIT_MODE_EXTERNAL => 'Crédito fora da empresa',
    ];

    /** A etapa em que a ligação ao crédito passa a fazer sentido (ecrãs 55/56). */
    public const CREDIT_STAGE = 'Processo em Análise de Crédito';

    /**
     * As propostas que contam: registadas e ainda em jogo.
     *
     * Uma proposta que chegou pelo link e ainda não foi registada NÃO está
     * aqui, de propósito — «recebida» não é «registada».
     */
    public function liveOffers()
    {
        return $this->offers()->live()->get();
    }

    /** O pedido de escolha activo (o único link do proprietário que abre). */
    public function activeOfferChoiceRequest(): ?RealEstateOfferChoiceRequest
    {
        return RealEstateOfferChoiceRequest::activeFor($this);
    }

    /**
     * A proposta que o proprietário escolheu, se escolheu **e se ela ainda
     * está em vigor** — derivada do pedido activo, nunca guardada no processo.
     * Se o pedido for substituído, a escolha deixa de valer com ele, e é assim
     * que tem de ser: a escolha era sobre aquela lista.
     *
     * O `live()` não é decoração. Sem ele, o proprietário escolhia pelo link,
     * o consultor recusava essa proposta, e o processo continuava a dizer que
     * o negócio era aquele — uma afirmação verdadeira sobre um estado que já
     * não existe, dentro da fatia que nomeia esse defeito.
     */
    public function ownerChosenOffer(): ?RealEstateOffer
    {
        $request = $this->activeOfferChoiceRequest();

        if (! $request || ! $request->chosen_offer_id) {
            return null;
        }

        return $this->offers()->live()->whereKey($request->chosen_offer_id)->first();
    }

    /**
     * A proposta em que assenta o CPCV e a análise de crédito.
     *
     * ## Com o crédito aberto, o negócio deixa de ser derivado
     *
     * A partir do momento em que existe um processo de crédito, **o negócio é a
     * proposta sobre a qual ele foi aberto** (`credit_offer_id`) e mais nada.
     *
     * A razão não é que o módulo de crédito mande — é a **pergunta que cada
     * consumidor faz**, e o `credit_offer_id` responde certo a todas:
     *
     *  - `credit.deal` pergunta «para quem é este processo de crédito?». A
     *    resposta é um facto do outro módulo, com titular, Gestora e RGPD
     *    disparado em nome daquela pessoa;
     *  - `cpcv.deal` pergunta «contra que proposta foram escritas estas
     *    cláusulas?». É uma pergunta **sobre o passado**, que continua
     *    verdadeira independentemente do que o crédito faça a seguir —
     *    mostrar outra proposta seria o defeito da F3 ao contrário;
     *  - o `openCreditAnalysis` continua protegido pela idempotência do
     *    `open()`, e não precisa desta.
     *
     * O `live()` responde a «esta proposta ainda está em jogo?», que **não é a
     * pergunta que aqueles dois cartões fazem**. Sem crédito aberto, é: e aí o
     * `live()` está lá, nos dois ramos.
     *
     * Isto é a correcção do H1 da segunda ronda, e a forma importa. A guarda
     * `assertNoOpenCreditProcess()` fecha o `acceptOffer`, mas **o negócio
     * mudava por uma porta que a enumeração não apanhou**: recusar a proposta
     * do crédito (o `rejectOffer` não tem guarda), enviar ao proprietário uma
     * lista nova (o `sendOfferChoice` também não), e o proprietário escolher
     * outra pelo link público — e este `dealOffer()` caía no ramo da escolha e
     * devolvia a nova. O último passo é de alguém de fora.
     *
     * A resposta **não** é uma guarda em cada uma dessas portas — são três
     * guardas onde cabe uma autoridade, e é a forma que já falhou uma vez.
     *
     * **Sem `live()` neste ramo, e de propósito.** Se a proposta do crédito for
     * recusada ou retirada, o negócio continua a ser ela — é o que o processo
     * de crédito diz. O que o ecrã tem de fazer é dizer que ela já não está em
     * vigor (os payloads levam o estado), e não fingir que não há negócio
     * nenhum: um `deal: null` ao lado de um crédito aberto é tão falso como o
     * comprador errado.
     *
     * Sem crédito aberto, o negócio é derivado como antes: a aceite, e na falta
     * dela a escolhida pelo proprietário — **as duas pelo mesmo `live()`**, que
     * é a definição única de «esta proposta ainda conta» (H3 da primeira ronda).
     */
    public function dealOffer(): ?RealEstateOffer
    {
        if ($this->credit_proposal_id && $this->credit_offer_id) {
            // Consulta explícita e não a relação: este caminho corre com o
            // lazy loading proibido e `creditOffer` não vem no eager load.
            return $this->offers()->whereKey($this->credit_offer_id)->first();
        }

        return $this->offers()->live()->whereNotNull('accepted_at')->latest('accepted_at')->first()
            ?? $this->ownerChosenOffer();
    }

    /**
     * O negócio está preso ao crédito? (e portanto já não muda por aqui)
     *
     * É o que o ecrã lê para explicar porque é que a proposta que mostra pode
     * não ser a que o proprietário escolheu por último.
     */
    public function dealIsPinnedByCredit(): bool
    {
        return (bool) ($this->credit_proposal_id && $this->credit_offer_id);
    }
}
