<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Services\EmailNotificationService;
use App\Services\FundingDocumentRequestService;
use App\Services\RgpdCancellationNotifier;
use App\Services\RgpdConsentWithdrawalService;
use App\Services\RgpdWithdrawalCode;
use App\Support\ConsentDocumentScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

class RgpdConsentController extends Controller
{
    /** LF-100642: o contacto da equipa nas mensagens do código de retirada. */
    private const WITHDRAWAL_HELP = 'Se precisar de ajuda, escreva para financiamento@lfimovida.pt.';

    /**
     * LF-100480: um token substituído (pedido reenviado, email do titular
     * alterado) deixa de responder — 404, como um token que nunca existiu. Antes
     * o link antigo continuava a mostrar o formulário vivo. Só se substituem
     * pedidos por assinar nem recusar, por isso nenhum consentimento já dado
     * (e a sua retirada) fica inalcançável.
     */
    private function consentForToken(string $token, array $with = []): ProposalRgpdConsent
    {
        $consent = ProposalRgpdConsent::with($with)->where('token', $token)->firstOrFail();
        abort_if($consent->superseded_at !== null && $consent->signed_at === null, 404);

        return $consent;
    }

    public function show(string $token): Response
    {
        $consent = $this->consentForToken($token, ['accountHolder']);

        // Already-funded proposals can't be retired under RGPD because legal
        // retention duties (AML 7y, fiscal 10y) take precedence over Art. 17.
        // Surface that as its own state so the page renders a clear message
        // instead of an inviting "Retirar" button that would 4xx anyway.
        $isBlockedByFunding = $consent->isSigned()
            && $consent->proposal
            && $consent->proposal->funding()->exists();

        // isRejected() takes precedence over isSigned() because a retired
        // consent still has signed_at set (we only stamp rejected_at on top).
        // A co-holder wiped by the OTHER titular's withdrawal has no rejected_at
        // of his own: his row is anonymised instead (LF-100193).
        $wiped = $consent->isSigned() && !$consent->isRejected()
            && RgpdConsentWithdrawalService::isAnonymised($consent);

        // LF-252: on a funded process the withdrawal is partial (marketing,
        // WhatsApp and Mida stop; the data stays by law). Once recorded the
        // page says so instead of offering it again.
        $partialWithdrawnAt = $isBlockedByFunding ? RgpdConsentWithdrawalService::partialWithdrawnAt($consent) : null;

        // LF-1731: assinado e depois retirado pelo próprio titular é uma
        // RETIRADA, não uma recusa. Ia para `expired` e a página dizia
        // «Consentimento recusado — A tua recusa… foi registada» (validação do
        // cliente de 10/11). A recusa antes de assinar e a expiração (signed_at
        // nulo) continuam em `expired`.
        $withdrewAfterSigning = $consent->isSigned() && $consent->isRejected();

        $state = match (true) {
            RgpdConsentWithdrawalService::hasPendingErasure((int) $consent->proposal_id) => 'withdrawal_pending',
            $wiped                  => 'withdrawn',
            $partialWithdrawnAt !== null => 'withdrawal_partial',
            $isBlockedByFunding     => 'withdrawal_blocked',
            $withdrewAfterSigning   => 'withdrawn',
            $consent->isRejected()  => 'expired',
            $consent->isSigned()    => 'accepted',
            default                 => 'pending',
        };

        $holder = $consent->accountHolder;
        $showsClientData = in_array($state, ['pending', 'accepted'], true);

        return Inertia::render('Public/RgpdConsent', [
            'state' => $state,
            'token' => $consent->token,
            'clientName' => $showsClientData ? $consent->client_name : null,
            // Editable identity fields the holder confirms before consenting.
            // Pre-filled with the consultant's input (holder record); the
            // consent snapshot wins once the holder has saved corrections.
            //
            // LF-100642: os dados só viajam quando a página os mostra, e o NIF
            // completo só enquanto o titular o confirma para assinar. No recibo
            // basta o NIF mascarado.
            'clientData' => $showsClientData ? [
                'name'  => $consent->client_name ?? $holder?->name ?? '',
                'email' => $consent->client_email ?? $holder?->email ?? '',
                'nif'   => $state === 'pending'
                    ? ($consent->client_nif ?? $holder?->nif ?? '')
                    : RgpdWithdrawalCode::maskNif($consent->client_nif ?? $holder?->nif),
                'phone' => $consent->client_phone ?? $holder?->phone_number ?? '',
            ] : null,
            // LF-100642: como se confirma a retirada nos estados que a oferecem.
            'withdrawalConfirmation' => in_array($state, ['accepted', 'withdrawal_blocked'], true)
                ? RgpdWithdrawalCode::pageProps($consent, $this->withdrawalCodeAddress($consent))
                : null,
            'signedAt' => $consent->signed_at?->toIso8601String(),
            'rejectedAt' => $consent->rejected_at?->toIso8601String(),
            'withdrawnAt' => ($wiped || $withdrewAfterSigning) ? RgpdConsentWithdrawalService::withdrawnAt($consent)?->toIso8601String() : null,
            'partialWithdrawnAt' => $partialWithdrawnAt?->toIso8601String(),
            // True when the client actively pressed "Recusar" (ip captured).
            // False when the cron timeout set rejected_at automatically.
            'rejectedExplicit' => $consent->rejected_ip !== null,
            // A titular added to a process already under way (LF-100084):
            // his refusal does NOT close the process (see reject() above), so
            // the page must not tell him the proposal was refused.
            'isLateAddition' => $consent->isLateAddition(),
            // «Documentos Abrangidos» (LF-225): os documentos exigidos do TIPO DE
            // FINANCIAMENTO deste processo. A página pedia consentimento para um
            // conjunto de documentos que nunca mostrava — só dizia «Ex.: cartão de
            // cidadão, comprovativos de rendimento…». Mesma fonte e mesma lista
            // que os emails do fluxo e a prova de consentimento.
            'scopeDocuments' => ConsentDocumentScope::forProposal($consent->proposal),
            // LF-1494: on a company process the holder is a managing partner and
            // the page names the company they sign for. Null otherwise.
            'company' => \App\Models\ProposalRgpdConsent::companyFor($consent->proposal, $consent),
            // LF-1494: no document request goes out for this type yet, so the
            // page must not promise one after signing.
            'documentsPaused' => \App\Support\FundingDocumentsMode::paused($consent->proposal?->proposalDetails?->financing_type),
            // A resposta que o titular deu à caixa de marketing, para a página de
            // confirmação lha poder devolver: até aqui o cliente nunca via, em
            // lado nenhum, o que tinha respondido.
            'marketingConsent' => $consent->marketing_consent,
            // Estado actual do consentimento WhatsApp deste titular (LF-152). A
            // caixa é semeada com o `granted` — se aparecesse desmarcada com o
            // valor guardado a true, uma assinatura normal retirava em silêncio
            // uma autorização viva. A `source` escolhe a nota por baixo: dizer
            // «autorizaste nesta página» a quem nunca a abriu seria uma
            // afirmação que ele consegue desmentir.
            //
            // `offered` is false for a 2nd titular: the channel is the 1st
            // titular's, so asking the 2nd for a consent we would never act on
            // collects it for a purpose that does not exist. The rule is
            // enforced in AccountHolder::recordWhatsAppOptIn(); this prop is
            // what keeps the page from showing a box the server would ignore.
            'whatsappOptIn' => [
                'granted' => (bool) $holder?->whatsapp_opt_in,
                'source'  => $holder?->whatsapp_opt_in_source,
                'offered' => (bool) $holder?->first_holder,
            ],
        ]);
    }

    /**
     * LF-100642: envia ao titular o código que confirma a retirada. Só onde a
     * página oferece a retirada. Um envio falhado pede para tentar mais tarde;
     * não abre o recurso ao NIF.
     */
    public function sendWithdrawalCode(string $token)
    {
        $consent = $this->consentForToken($token, ['accountHolder']);
        abort_unless(
            $consent->isSigned() && ! $consent->isRejected()
                && ! RgpdConsentWithdrawalService::isAnonymised($consent)
                && ! RgpdConsentWithdrawalService::hasPendingErasure((int) $consent->proposal_id)
                && RgpdConsentWithdrawalService::partialWithdrawnAt($consent) === null,
            404
        );

        $error = RgpdWithdrawalCode::send(
            $consent,
            $this->withdrawalCodeAddress($consent),
            $consent->proposal,
            $consent->client_name,
            false,
            self::WITHDRAWAL_HELP,
        );

        return $error !== null
            ? back()->withErrors(['code' => $error])
            : redirect()->route('public.rgpd.show', ['token' => $consent->token]);
    }

    /**
     * LF-100642: o endereço atual do titular, que a equipa pode ter corrigido
     * depois da assinatura; o da assinatura só na falta dele.
     */
    private function withdrawalCodeAddress(ProposalRgpdConsent $consent): ?string
    {
        return $consent->accountHolder?->email ?: $consent->client_email;
    }

    public function accept(Request $request, string $token)
    {
        $consent = $this->consentForToken($token, ['accountHolder']);

        // Um processo retirado já foi expurgado e o withdraw() não volta a
        // correr: aceitar aqui o consentimento pendente de um co-titular
        // reescrevia nome, NIF e telefone no processo erradicado (LF-100200).
        if ($consent->proposal?->rgpdWithdrawn()) {
            abort(404);
        }

        if ($consent->isPending()) {
            $validated = $request->validate([
                'name'  => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'nif'   => ['required', 'digits:9'],
                'phone' => ['required', 'string', 'max:30'],
                // The mandatory acceptance of the CGU + Política de Privacidade
                // and of the sharing with the partner banks (XD «Fluxo 1 — RGPD
                // SEGUIMENTO»). Enforced on the SERVER, not only by disabling the
                // button: §4 of the consent proof declares that the titular "leu
                // e aceitou expressamente" both documents, and until now nothing
                // recorded that he was ever asked. 'accepted' takes the literal
                // "on" a plain HTML checkbox submits.
                'terms_accepted' => ['accepted'],
                // NOTE: marketing_consent is intentionally NOT validated here. It
                // is optional and must never block "Autorizar e avançar" — and a
                // plain HTML checkbox submits the literal "on", which a
                // ['nullable','boolean'] rule would reject with a 422 that takes
                // the whole mandatory form down. It is read below via
                // $request->boolean(), which coerces "on"/1/true and a missing
                // field without ever failing.
                //
                // whatsapp_opt_in is the OPPOSITE case and must be validated.
                // Unlike marketing_consent — which writes to a virgin column on
                // this consent row — it is pre-existing STORED state on the
                // holder, so an unconditional $request->boolean() would read a
                // missing field (a cached page, a non-browser POST) as false and
                // silently WITHDRAW a consent already recorded. 'sometimes' makes
                // an absent field mean "leave alone"; 'boolean' makes an explicit
                // null fail instead of being coerced into that same withdrawal —
                // the exact trap ProcessManagementController::updateAccountHolder
                // documents and WhatsAppReviewFixesTest guards.
                //
                // (The "plain HTML checkbox submits 'on'" reasoning above is now
                // stale: this page posts through Inertia's useForm, which
                // serialises real JSON booleans.)
                'whatsapp_opt_in' => ['sometimes', 'boolean'],
            ], [
                'name.required'  => 'Indica o teu nome.',
                'email.required' => 'Indica o teu email.',
                'email.email'    => 'Indica um email válido.',
                'nif.required'   => 'Indica o teu NIF.',
                'nif.digits'     => 'O NIF deve ter 9 dígitos.',
                'phone.required' => 'Indica o teu contacto telefónico.',
                'terms_accepted.accepted' => 'Tens de aceitar as Condições Gerais de Utilização e a Política de Privacidade para avançar.',
            ]);

            // Record the real answer (true/false) as a first-class Art. 7 fact,
            // stamped at signing time with the same ip/user-agent already
            // captured for the intermediação consent below. $request->boolean()
            // coerces a missing checkbox — and the literal "on" a plain HTML
            // checkbox submits — to a clean bool, so a stray "on" can never block
            // the mandatory flow. A stored `false` ("asked, declined") is
            // distinct from the pre-feature `null` ("never asked").
            $marketingConsent = $request->boolean('marketing_consent');

            // LF-1494: freeze the company the partner signed for, so the proof
            // that goes to the banks does not change when the process is edited.
            $company = \App\Models\ProposalRgpdConsent::companyFor($consent->proposal);

            $consent->update([
                'company_name'         => $company['name'] ?? null,
                'company_nif'          => $company['nif'] ?? null,
                'company_email'        => $company['email'] ?? null,
                'client_name'          => $validated['name'],
                'client_email'         => $validated['email'],
                'client_nif'           => $validated['nif'],
                'client_phone'         => $validated['phone'],
                'signed_at'            => now(),
                'signed_ip'            => $request->ip(),
                'signed_user_agent'    => substr((string) $request->userAgent(), 0, 255),
                'marketing_consent'    => $marketingConsent,
                'marketing_consent_at' => now(),
            ]);

            // Propagate the holder-confirmed data back to the account holder so
            // the rest of the funding process (emails, document requests, staff
            // views) uses the corrected/completed values rather than what the
            // consultant originally typed.
            if ($holder = $consent->accountHolder) {
                $holder->name         = $validated['name'];
                $holder->email        = $validated['email'];
                $holder->phone_number = $validated['phone'];
                $holder->nif          = $validated['nif'];

                // WhatsApp consent, given (or withdrawn) by the titular himself
                // on this page — LF-152.
                //
                // Only ever acted on when the field is actually PRESENT: absent
                // has to mean "leave alone", never "withdraw". See the validation
                // note above for why that distinction is load-bearing here and
                // not for marketing_consent.
                //
                // Deliberately AFTER the phone write: the authorisation then
                // applies to the number the client has just confirmed, which is
                // the number the channel will actually message.
                if (array_key_exists('whatsapp_opt_in', $validated)) {
                    $holder->recordWhatsAppOptIn(
                        (bool) $validated['whatsapp_opt_in'],
                        AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
                        AccountHolder::WHATSAPP_CONSENT_TEXT,
                        null,
                        $request->ip(),
                    );
                }

                $holder->save();
            }

            // The marketing answer reaches the OPERATIONAL register too (LF-100128).
            // The column above stays as the Art. 7 evidence and is never rewritten;
            // this row is what gives the person a confirmation token, an
            // unsubscribe page and a line in Admin → Consentimentos de Marketing.
            // Without it, someone who ticked the box on this page was invisible to
            // every one of those and had no way out at all, while the proof kept
            // printing "Autorizado".
            //
            // Only an opt-in creates a row: a decline is already recorded as
            // `false` on the consent, and writing a declined row here would put a
            // person who said no into the register.
            //
            // Deliberately AFTER the consent and holder writes, and wrapped: the
            // model's created hook sends the double opt-in email, and a failure in
            // the marketing register must never take down the mandatory consent the
            // client just gave. record() already logs and returns null on error;
            // the catch covers the notifier the hook fires.
            $marketingRow = null;
            if ($marketingConsent) {
                try {
                    $marketingRow = MarketingConsent::record(
                        MarketingConsent::SOURCE_CREDIT_PROCESS,
                        $validated['email'],
                        true,
                        $consent,
                        $validated['name'],
                    );

                    // Ativa já, sem segunda camada de confirmação.
                    //
                    // O duplo opt-in do #209 existe para provar que a caixa de
                    // correio é da pessoa — indispensável num formulário público,
                    // onde qualquer um escreve o endereço de outro. Aqui isso já
                    // está provado, e melhor: o titular só chegou à página de
                    // assinatura através de um token de 64 caracteres que enviámos
                    // para aquele endereço, e assinou com data, IP e user-agent
                    // guardados. Um clique de confirmação provaria exatamente o
                    // mesmo e menos do que a assinatura.
                    //
                    // Manter a camada custava consentimentos verdadeiros: quem não
                    // clicasse ficava com «Autorizado» na prova assinada e uma
                    // subscrição que nunca ativava — a contradição entre as duas
                    // fontes que a LF-100128 existe para eliminar, reintroduzida de
                    // propósito e em silêncio.
                    //
                    // A saída fica a um clique: o email de confirmação do RGPD leva
                    // a ligação de anulação, o que também fecha o caso de alguém ter
                    // escrito na página o endereço de outra pessoa.
                    //
                    // saveQuietly: o carimbo não é um novo consentimento, é o mesmo
                    // ato registado noutra tabela; não deve acordar observadores.
                    $marketingRow?->forceFill(['confirmed_at' => now()])->saveQuietly();
                } catch (\Throwable $e) {
                    Log::warning('RGPD marketing opt-in not mirrored to marketing_consents', [
                        'consent_id' => $consent->id,
                        'error'      => $e->getMessage(),
                    ]);
                }
            }

            // Send the individual confirmation email to the holder that just signed,
            // serving both as UX feedback and as RGPD evidence (Art. 7.1).
            try {
                $proposal = $consent->proposal;
                $proposal?->loadProposalDetails();
                $details = $proposal?->proposalDetails;
                $pendingCount = $proposal
                    ? $proposal->proposalRgpdConsents()
                        ->whereNull('signed_at')->whereNull('rejected_at')->whereNull('superseded_at')
                        ->count()
                    : 0;

                EmailNotificationService::send(
                    'rgpd_consent_confirmed',
                    [
                        'client_name'           => $consent->client_name,
                        'client_email'          => $consent->client_email,
                        'client_nif'            => $consent->client_nif,
                        'client_phone'          => $consent->client_phone,
                        'signed_at_formatted'   => optional($consent->fresh()->signed_at)->format('d-m-Y H:i:s'),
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
                        'marketing_consent'     => $consent->fresh()->marketing_consent,
                        // A saída, a um clique, para quem autorizou as comunicações
                        // de marketing — e a rede de segurança para o caso de alguém
                        // ter escrito na página o endereço de outra pessoa.
                        'marketing_unsubscribe_url' => ($marketingRow && !empty($marketingRow->unsubscribe_token))
                            ? $marketingRow->unsubscribeUrl()
                            : null,
                        'scope_documents'       => \App\Support\ConsentDocumentScope::forProposal($proposal),
                        // Este email sai DEPOIS da assinatura: «depois de autorizares»
                        // já não se aplica.
                        'scope_note'            => 'Vamos pedir-te estes documentos em breve.',
                        // LF-1494: the company signed for, and no «pedido de
                        // documentos em breve» while that type's list is paused.
                        'company'               => \App\Models\ProposalRgpdConsent::companyFor($proposal, $consent->fresh()),
                        'documents_paused'      => \App\Support\FundingDocumentsMode::paused($details?->financing_type),
                    ],
                    $proposal,
                    $consent->client_email
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to send rgpd_consent_confirmed', [
                    'consent_id' => $consent->id,
                    'error'      => $e->getMessage(),
                ]);
            }

            // Only advance the funnel when EVERY titular has a signed, live
            // consent. With multiple holders, the slowest one gates the
            // transition. Counting pending ROWS here instead let a process with
            // a titular who never got a row (LF-100147) advance and email a
            // docs-request link its own upload page then refuses — the same
            // holder-counting the stage gate and the public docs page use, so
            // the three cannot disagree.
            $proposal = $consent->proposal;
            if ($proposal && in_array($proposal->stage, ['Novo', 'RGPD enviado'], true)) {
                if ($proposal->pendingRgpdHolderNames() === []) {
                    // All holders signed. We deliberately skip an intermediate
                    // "RGPD Submetido" stage write — it would be overwritten in
                    // the next call. The acceptance milestone is captured by the
                    // signed_at timestamps on the consent rows plus the
                    // ProposalStatusHistory entry added inside dispatch().
                    try {
                        FundingDocumentRequestService::dispatch($proposal);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to dispatch docs request after RGPD complete', [
                            'proposal_id' => $proposal->id,
                            'error'       => $e->getMessage(),
                        ]);
                    }

                    // Notify the staff responsible (criador, atribuído, responsável
                    // hierárquico) + a gestão de crédito (CreditManager/CEO) that the
                    // RGPD is fully signed. Recipients are configurable in
                    // /admin/definicoes-email. Works for both public (creator_id null)
                    // and staff-created proposals — the roles guarantee a recipient.
                    try {
                        $proposal->loadProposalDetails();
                        $details = $proposal->proposalDetails;
                        $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
                            ?? $details?->accountHolders()->first();

                        EmailNotificationService::send(
                            'funding_rgpd_signed',
                            [
                                'proposal_id'         => $proposal->id,
                                'proposal_number'     => $proposal->number,
                                'client_name'         => $firstHolder?->name,
                                'financing_type'      => \App\Support\FinancingType::isCompany($details?->financing_type)
                                    ? \App\Support\FinancingType::label($details?->financing_type)
                                    : $details?->financing_type,
                                'signed_at_formatted' => now()->format('d-m-Y H:i'),
                                'proposal_detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
                                // LF-1494: a company process names its company and,
                                // with documents paused, did not move on by itself.
                                'company_name'        => \App\Support\FinancingType::isCompany($details?->financing_type) ? $details?->company_name : null,
                                'documents_paused'    => \App\Support\FundingDocumentsMode::paused($details?->financing_type),
                            ],
                            $proposal
                        );
                    } catch (\Throwable $e) {
                        Log::warning('Failed to send funding_rgpd_signed notification', [
                            'proposal_id' => $proposal->id,
                            'error'       => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        return redirect()->route('public.rgpd.show', ['token' => $consent->token]);
    }

    public function reject(Request $request, string $token)
    {
        $consent = $this->consentForToken($token);

        // Post-acceptance withdrawal: defer to the dedicated service which
        // handles document purge + PII anonymisation + staff notifications.
        // Pre-acceptance refusal keeps the original (lighter) path below.
        if ($consent->isSigned()) {
            // LF-100642: uma retirada já registada não pede confirmação nenhuma.
            // Nas outras, o código de uso único enviado ao titular; o NIF só onde
            // o código não pode chegar (RgpdWithdrawalCode::method).
            $alreadyWithdrawn = $consent->isRejected()
                || RgpdConsentWithdrawalService::isAnonymised($consent)
                || RgpdConsentWithdrawalService::hasPendingErasure((int) $consent->proposal_id);
            $address = $this->withdrawalCodeAddress($consent);

            if ($alreadyWithdrawn) {
                // Sem confirmação não se chama o serviço: num processo financiado
                // ele registaria a retirada parcial. Só se diz o que já está registado.
                $result = RgpdConsentWithdrawalService::hasPendingErasure((int) $consent->proposal_id)
                    ? RgpdConsentWithdrawalService::RESULT_PENDING_ERASURE
                    : RgpdConsentWithdrawalService::RESULT_ALREADY_WITHDRAWN;
            } elseif (RgpdWithdrawalCode::method($address) === RgpdWithdrawalCode::METHOD_CODE) {
                $validated = $request->validate(['code' => ['required', 'string']], ['code.required' => RgpdWithdrawalCode::CODE_REQUIRED_MESSAGE]);

                if (($codeError = RgpdWithdrawalCode::verify($consent, $address, $validated['code'], self::WITHDRAWAL_HELP)) !== null) {
                    return back()->withErrors(['code' => $codeError]);
                }

                $result = RgpdConsentWithdrawalService::withdrawConfirmed($consent, $request);
            } else {
                $validated = $request->validate([
                    'nif' => ['required', 'string'],
                ], [
                    'nif.required' => 'Indica o NIF do titular para confirmares a retirada.',
                ]);

                $result = RgpdConsentWithdrawalService::withdraw($consent, $validated['nif'], $request);
            }

            return match ($result) {
                RgpdConsentWithdrawalService::RESULT_PENDING_ERASURE,
                RgpdConsentWithdrawalService::RESULT_OK =>
                    redirect()->route('public.rgpd.show', ['token' => $consent->token]),
                RgpdConsentWithdrawalService::RESULT_ALREADY_WITHDRAWN =>
                    $consent->isRejected()
                        ? redirect()->route('public.rgpd.show', ['token' => $consent->token])
                        : back()->withErrors(['rgpd_withdraw' => 'O consentimento já foi retirado'.(($at = RgpdConsentWithdrawalService::withdrawnAt($consent)) ? ' em '.$at->format('d/m/Y') : '').' e os dados deste processo já foram apagados. Não é preciso fazer mais nada.']),
                RgpdConsentWithdrawalService::RESULT_NIF_MISMATCH =>
                    back()->withErrors(['nif' => 'NIF não confere com o titular deste consentimento.']),
                // LF-252: funded — data kept by law, consent-only processing stopped.
                RgpdConsentWithdrawalService::RESULT_PARTIAL =>
                    redirect()->route('public.rgpd.show', ['token' => $consent->token]),
            };
        }

        if ($consent->isPending()) {
            $rejectedStatusId = ProposalStatus::where('slug', 'funding-rgpd-rejected')->value('id');

            // A titular added to a process already under way (LF-100084) must
            // not be able to close it with a single click. Behind him can sit
            // months of work — the 1st titular's consent, his documents, an
            // approved documentation — and "Recusado RGPD" is terminal: it
            // locks editing and no stage endpoint accepts it as a target, so
            // the gestor(a) could not undo it from the UI. His refusal is
            // recorded and parked instead: the process stays where it is,
            // held by the ordinary consent gate, and the gestor(a) decides
            // (normally by removing the titular again).
            $isLateAddition = $consent->isLateAddition();

            // Read before the transaction stamps 'Recusado RGPD' over it — the
            // co-holder email states where the process was when it closed.
            $stageBeforeCancellation = $consent->proposal?->stage;

            // LF-100470: um processo que já terminou (Cancelado, Descontinuado,
            // Escriturado, ou já Recusado RGPD) fica como está. A recusa fica
            // registada no consentimento e no histórico, mas não reescreve a
            // etapa para «Recusado RGPD» nem manda emails a ninguém.
            //
            // Decidido DENTRO da transação, com a linha do processo bloqueada:
            // um cancelamento que feche entre a leitura de cima e a escrita não
            // pode ser pisado por uma cópia antiga.
            $alreadyClosed = false;

            DB::transaction(function () use ($consent, $request, $rejectedStatusId, $isLateAddition, &$alreadyClosed, &$stageBeforeCancellation) {
                $lockedStage = Proposal::whereKey($consent->proposal_id)->lockForUpdate()->value('stage');
                if ($lockedStage !== null) {
                    $stageBeforeCancellation = $lockedStage;
                    $alreadyClosed = in_array($lockedStage, Proposal::COMPLETED_STAGES, true);
                }

                $consent->update([
                    'rejected_at'         => now(),
                    'rejected_ip'         => $request->ip(),
                    'rejected_user_agent' => substr((string) $request->userAgent(), 0, 255),
                ]);

                $proposal = $consent->proposal;
                if (!$proposal) {
                    return;
                }

                if ($alreadyClosed) {
                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $proposal->proposal_status_id,
                        'user_id'            => $consent->consultant_id,
                        'description'        => 'O cliente recusou o RGPD na página pública (' . $consent->client_name
                            . ') quando o processo já estava em «' . $stageBeforeCancellation . '». A etapa não foi alterada.',
                    ]);

                    return;
                }

                if ($isLateAddition) {
                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $proposal->proposal_status_id,
                        'user_id'            => $consent->consultant_id,
                        'description'        => 'O titular acrescentado a meio do processo (' . $consent->client_name
                            . ') recusou o RGPD. O processo NÃO foi encerrado — remove o titular para retomar,'
                            . ' ou corrige os dados dele e envia um novo pedido.',
                    ]);

                    return;
                }

                if ($rejectedStatusId) {
                    $proposal->proposal_status_id = $rejectedStatusId;
                    $proposal->stage = 'Recusado RGPD';
                    $proposal->save();

                    ProposalStatusHistory::create([
                        'proposal_id'        => $proposal->id,
                        'proposal_status_id' => $rejectedStatusId,
                        'user_id'            => $consent->consultant_id,
                        'description'        => 'Cliente recusou explicitamente o RGPD na página pública',
                    ]);
                }
            });

            if ($alreadyClosed) {
                return redirect()->route('public.rgpd.show', ['token' => $consent->token]);
            }

            // Notify client (confirmation of rejection)
            try {
                EmailNotificationService::send(
                    'rgpd_consent_rejected',
                    [
                        'client_name'     => $consent->client_name,
                        'proposal_id'     => $consent->proposal_id,
                        'proposal_number' => $consent->proposal?->number,
                        // A refusal by a titular added mid-process refuses HIM,
                        // not the process — the template says so.
                        'reason'          => $isLateAddition ? 'late_addition_explicit' : 'client_explicit',
                        // LF-1494: a company process adds managing partners, not holders.
                        'holder_noun'     => \App\Models\ProposalRgpdConsent::companyFor($consent->proposal) ? 'sócio-gerente' : 'titular',
                    ],
                    $consent->proposal,
                    $consent->client_email
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to send rgpd_consent_rejected after client reject', [
                    'consent_id' => $consent->id,
                    'error'      => $e->getMessage(),
                ]);
            }

            // Notify staff (creator + CreditManager) — same channel as the
            // cron-driven expiry, but tagged with reason='client_explicit'
            // so future templates/UIs can distinguish.
            try {
                EmailNotificationService::send(
                    'rgpd_consent_expired',
                    [
                        // LF-100504: só o número do processo e ids, como na
                        // retirada (LF-100375) — o sino ao staff sobrevive à recusa.
                        'proposal_id'     => $consent->proposal_id,
                        'proposal_number' => $consent->proposal?->number,
                        'sent_at'         => optional($consent->sent_at)->format('Y-m-d H:i'),
                        'rejected_at'     => optional($consent->fresh()->rejected_at)->format('Y-m-d H:i'),
                        'reason'          => $isLateAddition ? 'late_addition_explicit' : 'client_explicit',
                        // LF-1494: a company process adds managing partners, not holders.
                        'holder_noun'     => \App\Models\ProposalRgpdConsent::companyFor($consent->proposal) ? 'sócio-gerente' : 'titular',
                    ],
                    $consent->proposal
                );
            } catch (\Throwable $e) {
                Log::warning('Failed to send rgpd_consent_expired after client reject', [
                    'consent_id' => $consent->id,
                    'error'      => $e->getMessage(),
                ]);
            }

            // Warn co-holders who already signed that the process was closed.
            // The refusing consent is unsigned, so it's naturally excluded.
            //
            // Skipped for a titular added mid-process: the process was NOT
            // closed, so telling the 1st titular it was would be false — and
            // he would read it as losing work he has already done.
            if ($consent->proposal && !$isLateAddition) {
                $signed = $consent->proposal->proposalRgpdConsents()
                    ->whereNotNull('signed_at')
                    ->whereNull('rejected_at')
                    ->whereNull('superseded_at')
                    ->get(['client_email', 'client_name']);

                if ($signed->isNotEmpty()) {
                    RgpdCancellationNotifier::notify(
                        $consent->proposal,
                        $signed->map(fn ($c) => ['email' => $c->client_email, 'name' => $c->client_name])->all(),
                        $stageBeforeCancellation
                    );
                }
            }
        }

        return redirect()->route('public.rgpd.show', ['token' => $consent->token]);
    }

    /**
     * Change JUST the WhatsApp permission, after the RGPD consent is signed.
     *
     * Article 7(3): withdrawing a consent has to be as easy as giving it. Until
     * now the only thing this page offered was withdrawing the RGPD consent
     * ITSELF, which cancels the financing process — a client who simply did not
     * want WhatsApp any more had to blow up his own application to stop it, or
     * phone someone. That is not a withdrawal mechanism, it is a deterrent.
     *
     * Deliberately NOT gated on isPending(): the whole point is that it works
     * after signing. It touches nothing but the five opt-in columns, so the
     * process, the consent and its evidence are untouched either way.
     */
    public function updateWhatsAppConsent(Request $request, string $token)
    {
        $consent = $this->consentForToken($token, ['accountHolder']);

        // A refused or expired consent has no channel to speak of, and a page
        // showing that state must not be able to turn one on.
        if (! $consent->isSigned()) {
            abort(404);
        }

        $validated = $request->validate([
            'whatsapp_opt_in' => 'required|boolean',
        ]);

        // Assinado não chega para DAR a permissão: num processo retirado (pelo
        // outro titular, por exemplo) o opt-in gravava a prova — IP incluído —
        // depois do expurgo. RETIRÁ-LA continua sempre possível (Art. 7(3)): só
        // limpa as colunas, e um processo recusado sem expurgo (prazo, recusa
        // antes de assinar) ainda pode ter o canal ligado.
        if ($validated['whatsapp_opt_in'] && $consent->proposal?->rgpdWithdrawn()) {
            abort(404);
        }

        if ($consent->accountHolder) {
            // One transaction with the holder row locked: a double click (two
            // requests with the same value) reads the second before-value after
            // the first has committed, so it writes no second line.
            DB::transaction(function () use ($consent, $validated, $request) {
                // LF-100724 — a linha do PROCESSO primeiro, como a retirada
                // (RgpdConsentWithdrawalService). A verificação lá de cima corre
                // fora de qualquer bloqueio: uma retirada que acabasse entre ela e
                // esta escrita via o opt-in e o IP voltarem depois do expurgo.
                $proposal = $consent->proposal_id
                    ? \App\Models\Proposal::whereKey($consent->proposal_id)->lockForUpdate()->first()
                    : null;
                if ($validated['whatsapp_opt_in'] && $proposal?->rgpdWithdrawn()) {
                    abort(404);
                }
                $holder = AccountHolder::whereKey($consent->account_holder_id)->lockForUpdate()->first();
                if (! $holder) {
                    return;
                }
                $before = (bool) $holder->whatsapp_opt_in;
                // recordWhatsAppOptIn owns the transition: it stamps the evidence on
                // a grant and clears all five columns on a withdrawal, so a retired
                // permission leaves nothing behind that still reads as one.
                $holder->recordWhatsAppOptIn(
                    (bool) $validated['whatsapp_opt_in'],
                    AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
                    AccountHolder::WHATSAPP_CONSENT_TEXT,
                    null,
                    $request->ip(),
                );
                // recordWhatsAppOptIn only assigns — every caller saves. accept()
                // does it as part of saving the holder's corrected contact details;
                // here there is nothing else to write, so it has to be explicit.
                $holder->save();

                // LF-1646: a permission given or withdrawn is evidence (Art. 7), so
                // it leaves a line on the process in any stage — withdrawPartially
                // only covers funded processes. Written only when the value really
                // moved: the same value twice, or a refused grant (2nd titular),
                // is no event. The text names the holder by position only, never
                // name, contact or IP (LF-100375).
                $after = (bool) $holder->whatsapp_opt_in;
                if ($after !== $before && $consent->proposal_id) {
                    \App\Services\WhatsAppConsentHistory::byClient(
                        (int) $consent->proposal_id,
                        $consent->proposal?->proposal_status_id,
                        $consent->consultant_id,
                        (bool) $holder->first_holder,
                        $after,
                    );
                }
            });
        }

        return redirect()->route('public.rgpd.show', ['token' => $consent->token]);
    }
}
