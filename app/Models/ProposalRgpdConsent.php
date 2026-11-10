<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ProposalRgpdConsent extends Model
{
    use HasFactory;

    protected $guarded = [];

    /**
     * Atributos ocultos na serialização (toArray/toJson, payloads Inertia, respostas API).
     *
     * O IP e o user-agent com que o titular assinou ou recusou o consentimento são prova
     * de auditoria: ficam na base de dados, mas não têm de sair para browser nenhum. Hoje
     * todos os leitores (RgpdConsentController, ProcessManagementController) mapeiam campo
     * a campo e apenas testam `rejected_ip !== null`, pelo que isto é defesa em profundidade
     * contra uma futura regressão que passe o modelo inteiro para uma prop.
     */
    protected $hidden = [
        'signed_ip',
        'signed_user_agent',
        'rejected_ip',
        'rejected_user_agent',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'signed_at' => 'datetime',
        'rejected_at' => 'datetime',
        'superseded_at' => 'datetime',
        // Nullable on purpose: null = "not collected" (consent predates the
        // granular-marketing feature). Laravel's boolean cast preserves null.
        'marketing_consent' => 'boolean',
        'marketing_consent_at' => 'datetime',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $consent) {
            if (empty($consent->token)) {
                $consent->token = self::generateUniqueToken();
            }
        });
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::where('token', $token)->exists());

        return $token;
    }

    /**
     * Public URL the 1st titular should follow to retire (or revisit) his RGPD
     * consent — for the emails addressed to HIM (docs requests, reminders,
     * expiries). Returns null for legacy proposals that never went through the
     * consent flow, so callers can skip injection silently.
     *
     * LF-252 (#819 review): fails closed. It used to fall back to the latest
     * active consent when no holder was flagged first_holder — which could be
     * the 2nd titular's page, sent to the 1st. Now: the flagged 1st titular,
     * or the only titular of the process; anything else gets no link. The
     * shared-address rule of withdrawUrlForHolder() applies too.
     */
    public static function withdrawUrlForProposal(?\App\Models\Proposal $proposal): ?string
    {
        if (!$proposal) {
            return null;
        }

        $holders = self::processHolders($proposal);
        $first = $holders->where('first_holder', true);
        $holder = $first->count() === 1 ? $first->first() : ($holders->count() === 1 ? $holders->first() : null);

        return $holder ? self::withdrawUrlForHolder($proposal, (int) $holder->id) : null;
    }

    /** Every account holder of the process (via its funding_proposals row). */
    private static function processHolders(\App\Models\Proposal $proposal): \Illuminate\Support\Collection
    {
        $detailIds = \Illuminate\Support\Facades\DB::table('funding_proposals')->where('proposal_id', $proposal->id)->pluck('id');

        return $detailIds->isEmpty()
            ? collect()
            : \App\Models\AccountHolder::whereIn('funding_proposal_id', $detailIds)->get(['id', 'email', 'first_holder']);
    }

    /**
     * LF-252 — the withdrawal link of ONE titular, for an email addressed to
     * him alone: his own consent, so the page shows HIS data and asks for HIS
     * NIF. Null when he has no consent row, or when his address is shared with
     * another titular of the process (that mailbox is not his alone, and the
     * page would show his NIF, email and phone to the other one).
     */
    public static function withdrawUrlForHolder(?\App\Models\Proposal $proposal, ?int $accountHolderId): ?string
    {
        if (! $proposal || ! $accountHolderId) {
            return null;
        }

        $consent = self::where('proposal_id', $proposal->id)
            ->where('account_holder_id', $accountHolderId)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();
        if (! $consent) {
            return null;
        }

        $addresses = self::recipientAddressesByHolder($proposal);
        $own = $addresses[$accountHolderId] ?? [];
        foreach ($addresses as $holderId => $emails) {
            if ($holderId !== $accountHolderId && array_intersect($own, $emails) !== []) {
                return null;
            }
        }

        return route('public.rgpd.show', ['token' => $consent->token]);
    }

    /**
     * LF-252 — the withdrawal link for the person an email is addressed to,
     * resolved by that ADDRESS: the one titular whose holder record or active
     * consent carries it. No match, or more than one titular on the address,
     * means no link — never another titular's page.
     */
    public static function withdrawUrlForRecipient(?\App\Models\Proposal $proposal, ?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));
        if (! $proposal || $email === '') {
            return null;
        }

        $matches = [];
        foreach (self::recipientAddressesByHolder($proposal) as $holderId => $emails) {
            if (in_array($email, $emails, true)) {
                $matches[] = $holderId;
            }
        }

        return count($matches) === 1 ? self::withdrawUrlForHolder($proposal, $matches[0]) : null;
    }

    /**
     * Every address each titular of the process is known by: his holder
     * record and his active consents, normalised.
     *
     * @return array<int, string[]> account_holder_id => addresses
     */
    private static function recipientAddressesByHolder(\App\Models\Proposal $proposal): array
    {
        $normalise = fn ($e) => mb_strtolower(trim((string) $e));
        $map = [];

        $consents = self::where('proposal_id', $proposal->id)
            ->whereNull('superseded_at')
            ->whereNotNull('account_holder_id')
            ->get(['account_holder_id', 'client_email']);

        // EVERY holder of the process, also those without a consent row: a 2nd
        // titular who has not signed yet but uses the 1st one's address shares
        // that mailbox all the same (#819 review).
        $holders = self::processHolders($proposal)
            ->merge(\App\Models\AccountHolder::whereIn('id', $consents->pluck('account_holder_id'))->get(['id', 'email', 'first_holder']));
        foreach ($holders as $h) {
            $map[(int) $h->id][] = $normalise($h->email);
        }

        // LF-100646: o email do consentimento é prova do que foi assinado. Só
        // conta quando o titular não tem endereço: um titular que mudou de
        // email já não partilha a caixa antiga com ninguém.
        foreach ($consents as $c) {
            if (array_filter($map[(int) $c->account_holder_id] ?? []) === []) {
                $map[(int) $c->account_holder_id][] = $normalise($c->client_email);
            }
        }

        return array_map(fn ($emails) => array_values(array_unique(array_filter($emails))), $map);
    }

    /**
     * LF-100646 — para onde falar com este titular hoje. client_email fica como
     * prova do que foi assinado; depois de corrigido o email do titular, é a
     * caixa antiga. Um consentimento anonimizado fica como está.
     */
    public function currentEmail(): ?string
    {
        if ($this->client_name === \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER) {
            return $this->client_email;
        }

        $email = $this->account_holder_id
            ? \App\Models\AccountHolder::whereKey($this->account_holder_id)->value('email')
            : null;

        return filled($email) ? $email : $this->client_email;
    }

    /** LF-100646 — já há retirada registada (ou em curso): não se confirma o consentimento. */
    public function withdrawalAlreadyRecorded(): bool
    {
        return \App\Services\RgpdConsentWithdrawalService::hasPendingErasure((int) $this->proposal_id)
            || \App\Services\RgpdConsentWithdrawalService::partialWithdrawnAt($this) !== null;
    }

    /**
     * Confirmation email to the holder that signed: UX feedback and RGPD
     * evidence (Art. 7.1), and it carries the withdrawal link.
     */
    public function sendConfirmedEmail(?string $marketingUnsubscribeUrl = null): bool
    {
        try {
            $consent = $this->fresh();
            $proposal = $consent->proposal;
            $proposal?->loadProposalDetails();
            $details = $proposal?->proposalDetails;
            $pendingCount = $proposal
                ? $proposal->proposalRgpdConsents()
                    ->whereNull('signed_at')->whereNull('rejected_at')->whereNull('superseded_at')
                    ->count()
                : 0;
            $email = $consent->currentEmail();

            return (bool) \App\Services\EmailNotificationService::send(
                'rgpd_consent_confirmed',
                [
                    'client_name'           => $consent->client_name,
                    'client_email'          => $email,
                    'client_nif'            => $consent->client_nif,
                    'client_phone'          => $consent->client_phone,
                    'signed_at_formatted'   => optional($consent->signed_at)->format('d-m-Y H:i:s'),
                    'proposal_id'           => $consent->proposal_id,
                    'proposal_number'       => $proposal?->number,
                    'financing_type'        => $details?->financing_type,
                    // Lets the template tailor the "next step" copy: if other
                    // holders still need to sign, we say so; if it was the
                    // last signature, we hint the docs request is coming.
                    'remaining_signatures'  => $pendingCount,
                    'rgpd_withdraw_url'     => route('public.rgpd.show', ['token' => $consent->token]),
                    // O âmbito consentido, agora preenchido, e a resposta que
                    // o cliente deu à caixa de marketing — até aqui só o
                    // gestor a via, na prova (LF-225).
                    'marketing_consent'     => $consent->marketing_consent,
                    // A saída, a um clique, para quem autorizou as comunicações
                    // de marketing — e a rede de segurança para o caso de alguém
                    // ter escrito na página o endereço de outra pessoa.
                    'marketing_unsubscribe_url' => $marketingUnsubscribeUrl,
                    'scope_documents'       => \App\Support\ConsentDocumentScope::forProposal($proposal),
                    // Este email sai DEPOIS da assinatura: «depois de autorizares»
                    // já não se aplica.
                    'scope_note'            => 'Vamos pedir-te estes documentos em breve.',
                    // LF-1494: the company signed for, and no «pedido de
                    // documentos em breve» while that type's list is paused.
                    'company'               => self::companyFor($proposal, $consent),
                    'documents_paused'      => \App\Support\FundingDocumentsMode::paused($details?->financing_type),
                ],
                $proposal,
                $email
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send rgpd_consent_confirmed', [
                'consent_id' => $this->id,
                'error'      => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * LF-100646 — o email do titular foi corrigido e o token rodou: o aviso e o
     * link novo, sem nenhum dado dele (o endereço pode estar mal escrito).
     * Numa caixa partilhada com outro titular não há link (LF-252).
     *
     * @return string|null 'sent', 'failed', 'shared_address', or null if superseded
     */
    public function sendLinkReissuedEmail(string $email): ?string
    {
        try {
            $proposal = Proposal::find($this->proposal_id);
            $consent = self::whereKey($this->id)->where('token', $this->token)->first();
            // Fresh read after commit, outside any lock: a later correction/withdrawal makes this link
            // stale, and the notice only ever goes to the address this request wrote.
            if (! $proposal || ! $consent || $consent->superseded_at !== null || $consent->isRejected()
                || strcasecmp(trim((string) $consent->currentEmail()), trim($email)) !== 0
                || \App\Services\RgpdConsentWithdrawalService::isAnonymised($consent)
                || $consent->withdrawalAlreadyRecorded()) {
                return null;
            }
            if (self::withdrawUrlForHolder($proposal, $consent->account_holder_id) === null) {
                return 'shared_address';
            }
            if (! \App\Services\EmailNotificationService::addressesClient('rgpd_consent_confirmed', $proposal, $email)) {
                return 'failed';
            }

            return \App\Services\EmailNotificationService::send(
                'rgpd_consent_confirmed',
                [
                    'link_reissued'     => true,
                    'proposal_id'       => $consent->proposal_id,
                    'rgpd_withdraw_url' => route('public.rgpd.show', ['token' => $consent->token]),
                ],
                $proposal,
                $email
            ) ? 'sent' : 'failed';
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to send the reissued RGPD link', ['consent_id' => $this->id, 'error' => $e->getMessage()]);

            return 'failed';
        }
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function accountHolder()
    {
        return $this->belongsTo(AccountHolder::class);
    }

    public function consultant()
    {
        return $this->belongsTo(User::class, 'consultant_id');
    }

    public function scopeExpiredUnsigned($query, int $days = 7)
    {
        // Calendar-day arithmetic (send DATE → today), matching the reminder
        // command: the client keeps the whole of day 7 (which gets the
        // "expira hoje" final reminder) and expiry only fires from day 8 on.
        // Timestamp comparison would let a morning send expire on the same
        // 07:00 run that delivers the last-day alert.
        return $query
            ->whereNull('signed_at')
            ->whereNull('rejected_at')
            ->whereNull('superseded_at')
            ->whereNotNull('sent_at')
            ->whereDate('sent_at', '<=', today()->subDays($days + 1));
    }

    public function isPending(): bool
    {
        return $this->signed_at === null
            && $this->rejected_at === null
            && $this->superseded_at === null;
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    public function isRejected(): bool
    {
        return $this->rejected_at !== null;
    }

    public function isSuperseded(): bool
    {
        return $this->superseded_at !== null;
    }

    /**
     * Whether this consent belongs to a titular who joined a process that was
     * already under way (LF-100084), rather than one registered with it.
     *
     * Two things hang off this: such a consent is exempt from the 7-day
     * auto-refusal, and refusing it does not close the process. The deadline
     * exists to stop a brand-new process from sitting unsigned forever;
     * applying it to a titular added halfway would kill a process already deep
     * in the funnel — possibly with the 1st titular's documentation approved —
     * because the newcomer took a week to click. His consent is parked instead
     * and the gestor(a) chases him, or removes him.
     *
     * The question is about the TITULAR, so it is answered from
     * account_holders.added_at. Comparing consent timestamps against the
     * documents request — the first shape of this check — also matched the 1st
     * titular whenever his consent was recreated after an email correction,
     * quietly exempting an ordinary process from the deadline.
     *
     * relationLoaded/explicit query because preventLazyLoading is on outside
     * production.
     */
    public function isLateAddition(): bool
    {
        $holder = $this->relationLoaded('accountHolder')
            ? $this->accountHolder
            : $this->accountHolder()->first();

        return $holder?->added_at !== null;
    }

    /**
     * The company a managing partner signs for (LF-1494), or null when the
     * process is not a company type. A signed consent answers with what was
     * frozen at signing (company_* on the row); otherwise the process's current
     * company. Shape: ['name' => ?string, 'nif' => ?string, 'email' => ?string].
     */
    public static function companyFor(?\App\Models\Proposal $proposal, ?self $consent = null): ?array
    {
        if ($consent && $consent->company_name !== null) {
            return ['name' => $consent->company_name, 'nif' => $consent->company_nif, 'email' => $consent->company_email];
        }
        if (!$proposal) {
            return null;
        }
        if (!$proposal->relationLoaded('proposalDetails')) {
            $proposal->loadProposalDetails();
        }
        $details = $proposal->proposalDetails;
        if (!$details || !\App\Support\FinancingType::isCompany($details->financing_type)) {
            return null;
        }

        return ['name' => $details->company_name, 'nif' => $details->company_nif, 'email' => $details->company_email];
    }

    /**
     * Create (or refresh) the active consent for ONE holder and put the RGPD
     * request in their inbox. Returns the consent row; `sent_at` is null when
     * the email did not leave the system, which is what the detail page reads
     * to offer "Enviar novo pedido".
     *
     * Superseded consents (the holder's email was corrected) are left alone
     * for audit and a fresh row is created instead. A consent already signed
     * or refused is returned untouched and nothing is emailed: re-asking a
     * holder who has decided would both re-open a settled record and put a
     * confusing message in his inbox.
     */
    /**
     * @param  \App\Models\WhatsAppMessage|null  $whatsapp  Out-param: the ledger
     *         row when the WhatsApp half was actually attempted, null when a gate
     *         refused it. By reference and optional so existing callers stay as
     *         they are — only the "Reenviar" button needs to tell the gestor
     *         which channels the client was actually written to.
     */
    public static function dispatchForHolder(
        \App\Models\Proposal $proposal,
        AccountHolder $holder,
        ?int $consultantId = null,
        &$whatsapp = null
    ): self {
        $active = self::where('proposal_id', $proposal->id)
            ->where('account_holder_id', $holder->id)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();

        if ($active && ($active->signed_at !== null || $active->rejected_at !== null)) {
            return $active;
        }

        if ($active) {
            $active->update([
                'sent_at'      => now(),
                'client_email' => $holder->email,
                'client_name'  => $holder->name,
            ]);
            $consent = $active->fresh();
        } else {
            $consent = self::create([
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'consultant_id'     => $consultantId ?? $proposal->creator_id,
                'client_email'      => $holder->email,
                'client_name'       => $holder->name,
                'sent_at'           => now(),
            ]);
        }

        // WhatsApp goes out HERE, and not in dispatchForProposal's loop where it
        // used to sit (LF-152). That loop runs for every holder regardless of
        // what this method decided, so the send survived the early return above
        // — the one that exists precisely so a holder who has already SIGNED, or
        // REFUSED, is not asked again. A person who had refused the RGPD was
        // still receiving "precisa do seu consentimento RGPD, assine aqui" with
        // a live signing link. Past that guard, this consent is genuinely
        // pending and has just been (re)sent, which is exactly when the client
        // should hear about it.
        //
        // Being here also fixes the reverse: resendRgpdForHolder ("Enviar novo
        // pedido"), the resend on stage change and SecondHolderService all call
        // this method directly, so before this move they sent email only.
        //
        // Deliberately BEFORE the email-validity check below: the two channels
        // are independent, and a holder whose email is unusable is precisely the
        // one for whom WhatsApp is worth having.
        $whatsapp = self::sendRgpdWhatsApp($proposal, $holder, $consent);

        if (!filter_var($holder->email, FILTER_VALIDATE_EMAIL)) {
            $consent->update(['sent_at' => null]);
            \Illuminate\Support\Facades\Log::warning('RGPD consent NOT sent — invalid email for holder', [
                'proposal_id' => $proposal->id,
                'holder_id'   => $holder->id,
            ]);
            // LF-1133: o estado 'email_invalid' do titular já o diz no cartão;
            // isto põe a mesma falha no histórico do processo, ao lado das
            // outras, para que "Emails enviados" nunca minta por omissão.
            ProposalEmailLog::recordClientFailure(
                $proposal,
                'rgpd_consent_request',
                $holder->email,
                $holder->name,
                \App\Models\ProposalEmailLog::invalidAddressReason($holder->email)
            );

            return $consent->fresh();
        }

        $signingUrl = route('public.rgpd.show', ['token' => $consent->token]);
        $emailSent = \App\Services\EmailNotificationService::send(
            'rgpd_consent_request',
            [
                'client_name'        => $consent->client_name,
                'consultant_name'    => $proposal->creator?->name,
                'financing_type'     => $proposal->proposalDetails?->financing_type,
                'signing_url'        => $signingUrl,
                'rgpd_withdraw_url'  => $signingUrl,
                'proposal_id'        => $proposal->id,
                // Âmbito do consentimento (LF-225), o mesmo bloco que a página de
                // assinatura mostra. O NIF e o telefone ainda não existem neste
                // ponto — é o cliente que os preenche — e saem como «—».
                'client_email'       => $consent->client_email,
                'client_nif'         => $consent->client_nif,
                'client_phone'       => $consent->client_phone,
                'scope_documents'    => \App\Support\ConsentDocumentScope::forProposal($proposal),
                // LF-1494: the company the managing partner is signing for.
                'company'            => self::companyFor($proposal, $consent),
            ],
            $proposal,
            $consent->client_email
        );

        if (!$emailSent) {
            $consent->update(['sent_at' => null]);
            \Illuminate\Support\Facades\Log::warning('RGPD consent email NOT sent for holder', [
                'proposal_id' => $proposal->id,
                'consent_id'  => $consent->id,
                'holder_id'   => $holder->id,
            ]);
        }

        return $consent->fresh();
    }

    /**
     * Send the RGPD consent request over WhatsApp for one holder (LF-152).
     *
     * Best-effort and fully gated inside WhatsAppService — the feature flag, the
     * admin's channel choice, the holder's opt-in and the Meta credentials are
     * all checked there, so this is a no-op in every environment that has not
     * deliberately turned the channel on. sendToHolder() owns the try/catch, so
     * a WhatsApp problem can never abort a consent dispatch.
     *
     * The signing URL is rebuilt from the consent token because dispatchForHolder
     * owns the per-holder URL.
     */
    private static function sendRgpdWhatsApp(
        \App\Models\Proposal $proposal,
        AccountHolder $holder,
        self $consent
    ): ?\App\Models\WhatsAppMessage {
        $signingUrl = route('public.rgpd.show', ['token' => $consent->token]);

        // Template slot {{2}}. Two deliberate choices here:
        //
        // responsibleConsultant() (assignee ?? creator) and not creator: it is
        // what the rest of the app means by "consultor responsável", and on a
        // reassigned process the bare creator named the wrong person on WhatsApp
        // while the email named the right one.
        //
        // The fallback is load-bearing, not defensive. A public funding
        // submission has creator_id = null by design (FinanciamentoController:
        // "Public form, no creator"), and WhatsAppService refuses outright to
        // send a template with an empty slot — so without this, EVERY process
        // born on the public form had its RGPD WhatsApp silently refused, which
        // is precisely the case the client opt-in on that form exists to serve.
        //
        // "a equipa de crédito" and not the company name: the approved template
        // body already reads "{{2}} (Grupo L&F)", so the literal would render
        // "Grupo L&F (Grupo L&F) precisa do seu consentimento".
        $consultant = $proposal->responsibleConsultant()?->name ?? 'a equipa de crédito';

        return \App\Services\WhatsAppService::sendToHolder(
            $holder,
            $proposal,
            'rgpd_consent_request',
            [
                $consent->client_name,
                $consultant,
                $signingUrl,
            ],
            // Snapshot of the Meta template body, using all THREE variables in
            // order ({{1}} name, {{2}} consultant, {{3}} link) — the approved
            // template has to use them all. Short on purpose.
            //
            // This is the ledger's record of what the client was actually sent,
            // so it has to match the APPROVED template character for character —
            // including the trailing "Obrigado.", which is not decoration: Meta
            // refuses a template whose body ends in a variable, so every approved
            // template of ours that ends in a link carries a closing word.
            "Olá {$consent->client_name}, {$consultant} (Grupo L&F) precisa do seu consentimento RGPD. Assine aqui: {$signingUrl} Obrigado.",
        );
    }

    /**
     * Generate one consent record per account holder of the given proposal
     * and dispatch the RGPD consent request email to each. If at least one
     * email leaves the system, the proposal stage is promoted to
     * "RGPD enviado" and the creator is notified via funding_stage_changed.
     *
     * Centralised here (instead of being duplicated across the public and
     * staff creation flows) so the two entry points stay in lockstep.
     *
     * Returns true if at least one consent email was dispatched. A false
     * return is logged HERE, with the reason — this is the only place that
     * knows which of the three no-send paths applied (no details, no holders,
     * or every holder email failing). `$context` labels the entry point in
     * the log line; callers must still not discard the return silently.
     */
    public static function dispatchForProposal(\App\Models\Proposal $proposal, ?string $context = null): bool
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (!$details) {
            self::logDispatchNoop($proposal, $context, 'proposal has no proposalDetails');

            return false;
        }

        $holders = $details->accountHolders()->get();
        if ($holders->isEmpty()) {
            self::logDispatchNoop($proposal, $context, 'proposal has no account holders');

            return false;
        }

        $anyEmailSent = false;
        $firstHolderRecord = null;

        foreach ($holders as $holder) {
            if ($holder->first_holder) {
                $firstHolderRecord = $holder;
            }

            $consent = self::dispatchForHolder($proposal, $holder, $proposal->creator_id);

            if ($consent->sent_at !== null) {
                $anyEmailSent = true;
            }
        }

        if ($anyEmailSent) {
            $proposal->stage = 'RGPD enviado';
            $proposal->save();

            try {
                // Encaminha pela gestão central de Definições de Email: o serviço
                // resolve o criador (creator_id) e outros destinatários configurados
                // e respeita o toggle is_enabled do tipo 'funding_stage_changed'.
                \App\Services\EmailNotificationService::send('funding_stage_changed', [
                    'old_stage'       => 'Novo',
                    'new_stage'       => 'RGPD enviado',
                    'proposal_id'     => $proposal->id,
                    'proposal_number' => $proposal->number,
                    'client_name'     => $firstHolderRecord?->name,
                ], $proposal);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to notify creator of RGPD enviado stage', [
                    'proposal_id' => $proposal->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        if (!$anyEmailSent) {
            // Consent rows exist (dispatchForHolder created them) but not one
            // email left — different failure from the two above, and the rows
            // keep the RGPD gate closed, so the fix is a resend, not a create.
            self::logDispatchNoop($proposal, $context, 'consents created but no email was sent to any holder');
        }

        return $anyEmailSent;
    }

    /**
     * A no-op dispatch leaves a funding process without a single consent (or
     * without a single email out) — a state the RGPD gates now block, so it
     * must never pass silently (LF-100141).
     */
    private static function logDispatchNoop(\App\Models\Proposal $proposal, ?string $context, string $reason): void
    {
        \Illuminate\Support\Facades\Log::error('RGPD consent dispatch sent NOTHING — ' . $reason, [
            'proposal_id' => $proposal->id,
            'context'     => $context,
        ]);
    }
}
