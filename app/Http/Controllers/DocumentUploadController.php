<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Services\DocumentStorageService;
use App\Services\FundingDocumentRequestService;
use App\Services\PropertyDocumentRequestService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class DocumentUploadController extends Controller implements HasMiddleware
{
    /** LF-1934 (1): o ficheiro que não é PDF nem fotografia, na língua do cliente. */
    public const FILE_TYPE_MESSAGE = 'O documento tem de ser um PDF ou uma fotografia (JPG ou PNG).';

    /**
     * LF-1814: the language the client picked on /docs/{token} (flag
     * CLIENT_PAGE_TRANSLATION) also applies to this page's server messages
     * (lang/en.json). Flag off = the app locale, nothing changes.
     */
    public static function middleware(): array
    {
        return [\App\Http\Middleware\ClientPageLocale::class];
    }
    /**
     * O tamanho máximo de um ficheiro carregado pela página do cliente (KB).
     * LF-1792: o formulário que a gestora anexa a um pedido «Outros
     * documentos» tem o mesmo limite.
     */
    public const UPLOAD_MAX_KB = 16384;

    /**
     * LF-1835 — toda a resposta desta página volta à própria página do pedido,
     * nunca a um `back()`. O site manda `Referrer-Policy: no-referrer`, por isso
     * o `back()` cai no `_previous.url` da sessão; e abrir um ficheiro noutro
     * separador (`/ver/{id}`, um GET normal) grava ESSE endereço como anterior.
     * O upload seguinte respondia 302 para o PDF, o Inertia redirecionava o PDF
     * (resposta "vazia") outra vez para trás — para ele próprio — e o Chrome
     * desistia ao fim de 20 voltas: «Pedido sem resposta (Network Error)».
     */
    private static function backToRequest(): \Illuminate\Http\RedirectResponse
    {
        return redirect()->route('public.docs.show', ['token' => request()->route('token')]);
    }

    /**
     * LF-1835 — o mesmo para um ficheiro recusado na validação (.docx, > 16MB…):
     * o `$request->validate()` volta ao `url()->previous()`, que pode ser o PDF
     * aberto noutro separador, e o erro perdia-se a caminho do ficheiro.
     */
    private static function validateForRequest(Request $request, array $rules, array $messages = []): array
    {
        try {
            return $request->validate($rules, $messages);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e->redirectTo(route('public.docs.show', ['token' => $request->route('token')]));
        }
    }

    /**
     * O link público morre com a retirada de consentimento (LF-100200).
     *
     * As guardas desta página são o `docs_approved_at` e o
     * `documentsBlockedByPendingRgpd()`, e a segunda é FALSA depois de uma
     * retirada: `pendingRgpdHolderNames()` pergunta se o consentimento foi
     * ASSINADO, e um consentimento retirado foi — o `rejected_at` não entra
     * nessa conta. O link que está no email do cliente continuava, por isso, a
     * aceitar ficheiros para um processo já expurgado; e como o `withdraw()`
     * responde `already_withdrawn` a uma segunda passagem, nada voltaria a
     * apagá-los.
     *
     * Não se usa aqui o `rgpdFullyAccepted()`: esse também é falso ANTES de o
     * titular assinar, e nesse caso a página tem mesmo de abrir para lhe dizer
     * o que falta (é o que o `documentsBlockedByPendingRgpd()` trata). A
     * pergunta desta guarda é outra — o titular esteve dentro e saiu.
     *
     * 404, e não uma mensagem: depois do expurgo não há processo para explicar.
     */
    private static function abortIfRgpdWithdrawn(Proposal $proposal): void
    {
        if ($proposal->rgpdWithdrawn()) {
            abort(404);
        }
    }

    /**
     * A mesma guarda dentro da escrita, debaixo do bloqueio da linha do
     * processo — o withdraw() bloqueia a mesma linha à entrada. Sem isto, um
     * carregamento que leu o processo antes do commit da retirada guardava o
     * documento depois da varredura, sem expurgo nenhum à frente.
     *
     * A escrita recebe a cópia BLOQUEADA ($locked) e é sobre ela que decide:
     * o $proposal do controlador foi lido no início do pedido e pode já estar
     * desatualizado — ex.: a gestão aprovou a documentação entretanto
     * (LF-100442, «Avançar sem submissão do cliente»).
     */
    private static function underRgpdLock(Proposal $proposal, string $token, callable $write): mixed
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($proposal, $token, $write) {
            $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->first();
            // Email correction and withdrawal revoke the original request under this same lock.
            if (! $locked || ! hash_equals((string) $locked->docs_request_token, $token) || $locked->rgpdWithdrawn()) {
                abort(404);
            }

            return $write($locked);
        });
    }

    /**
     * LF-100551 — um processo fechado (Escriturado, Cancelado, Descontinuado,
     * Recusado RGPD) fecha o link inteiro, não só as escritas.
     *
     * O token não expira, e só o upload e o submit recusavam estas etapas: o
     * `show()` continuava a mostrar a página com o nome dos titulares e a lista
     * dos ficheiros, o `viewDocument()` a servir cada um (o Cartão de Cidadão
     * incluído) e o `deleteUpload()` a apagá-los, a quem tivesse ficado com o
     * URL do email. Uma só verificação para todas as rotas, sobre a lista do
     * modelo, para nunca voltarem a divergir (o mesmo que o LF-100127 fez no
     * link da escolha do banco).
     *
     * Uma etapa aberta para lá da fase documental (Documentos Aprovados,
     * simulações, Banco Selecionado, Crédito Aprovado…) NÃO fecha o link: o
     * cliente ainda vê o que enviou, e a secção «Imóvel» (LF-1460) é carregada
     * precisamente aí.
     */
    private static function isClosed(Proposal $proposal): bool
    {
        return in_array($proposal->stage, Proposal::COMPLETED_STAGES, true);
    }

    /**
     * LF-100470: um processo que já terminou não volta à vida por um link antigo.
     * O submit ressuscitava Cancelado/Descontinuado/Escriturado para «Documentos
     * em validação» e avisava a gestora. A resposta é a mesma de um pedido já
     * encerrado: volta à página com um erro, sem mexer na etapa nem mandar emails.
     */
    private static function closedRequestRefusal(Proposal $proposal, string $key = 'submit'): ?\Illuminate\Http\RedirectResponse
    {
        if (self::isClosed($proposal)) {
            return self::backToRequest()->withErrors([$key => __('Este pedido já foi encerrado. Se precisares de ajuda, fala com o teu consultor.')]);
        }

        return null;
    }

    /**
     * LF-1460 (revisão A do #535): com o processo para lá da fase documental
     * (ex.: «Banco Selecionado», ou avançado à mão sem aprovação) a secção da
     * análise é só de leitura. Um upload + «Submeter» dali devolvia o processo
     * a «Documentos em validação» — a etapa nunca recua a partir da página do
     * cliente (#514). A secção «Imóvel» tem as suas próprias guardas.
     */
    private static function analysisClosedRefusal(Proposal $proposal, string $key = 'file'): ?\Illuminate\Http\RedirectResponse
    {
        if ($proposal->analysisDocsClosedByStage()) {
            return self::backToRequest()->withErrors([$key => __('A fase de documentos do teu processo já terminou. Se precisares de enviar mais algum documento, fala com a tua gestora.')]);
        }

        return null;
    }

    /**
     * Public page where the client uploads requested documents.
     * Authenticated by the unique token in the URL.
     */
    public function show(string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);

        // LF-100551 — processo fechado: uma página que o diz, e nada do
        // processo (nem titulares, nem documentos). Página e não 404, para o
        // cliente perceber o que se passa em vez de julgar o link estragado.
        if (self::isClosed($proposal)) {
            return Inertia::render('Public/DocumentsRequest', [
                'token'           => $token,
                'linkUnavailable' => true,
            ]);
        }

        $proposal->loadProposalDetails();

        $details = $proposal->proposalDetails;
        if (!$details) {
            abort(404);
        }

        // Every holder, first holder first: a private process has at most two,
        // a company process (LF-1494) as many managing partners as it has.
        $holders = $details->accountHolders()->orderByDesc('first_holder')->orderBy('id')->get()->values();
        $firstHolder = $holders->first();
        $isCompany = \App\Support\FinancingType::isCompany($details->financing_type);
        $holderLabels = \App\Support\HolderLabel::forHolders($holders, $isCompany, 'title');

        $financingType = $details->financing_type ?? '';
        // The list the type is served on Documentos Exigidos. A legacy or
        // partially-filled proposal with no financing_type gets the «Crédito
        // Pessoal» list, so the page is never empty; staff can correct the
        // type on the detail page.
        // LF-1101: e os pedidos «Outros documentos» da gestora, opcionais.
        $requiredDocs = \App\Support\FundingDocumentsMode::rowsForProposal($financingType, $proposal->id);
        if (empty($financingType)) {
            $financingType = 'Análise de Crédito';
        }

        // Existing uploads grouped by required-doc id + holder id. Includes
        // shared (non-per-holder) docs, which have a null account_holder_id.
        $holderIds = $holders->pluck('id');
        $uploads = Document::where('proposal_id', $proposal->id)
            ->whereNotNull('funding_required_document_id')
            ->get()
            ->groupBy(fn ($d) => $d->funding_required_document_id . ':' . ($d->account_holder_id ?? 'null'));

        // Identity documents collected at proposal creation, stored as sensitive
        // identity docs not linked to a required-doc slot. The type the consultant
        // chose (cc / passport / titulo_residencia / other) is recorded in
        // identity_document_type. LF-1104: the document of the holder's own type
        // (account_holders.identity_document_type) pre-fills the identity slot —
        // a CC for a CC holder, a passport for a passport holder. One of another
        // type leaves the slot open. (Legacy docs predate identity_document_type
        // and were always CC → null = cc.)
        $identityDocs = Document::whereIn('account_holder_id', $holderIds)
            ->where('document_type', 'cc')
            ->where('is_sensitive', true)
            ->get()
            ->groupBy('account_holder_id');

        // Consent gate. The upload link survives a rewind — adding a 2.º
        // titular mid-process deliberately keeps docs_request_token and
        // docs_submitted_at so nothing the 1st titular sent is lost — which
        // means whoever holds the link could otherwise upload the new
        // titular's documents and submit them while he has consented to
        // nothing. That is both an RGPD breach and a way to walk the process
        // past the staff-side stage gate, so the page goes read-only until
        // every titular has signed.
        $pendingRgpdHolders = $proposal->documentsBlockedByPendingRgpd()
            ? $proposal->pendingRgpdHolderNames()
            : [];
        $awaitingRgpd = $pendingRgpdHolders !== [];

        $isSubmitted = $proposal->docs_submitted_at !== null;
        $isApproved = $proposal->docs_approved_at !== null;
        // A devolução só continua em aberto enquanto o cliente não voltar a
        // submeter.
        $rejectionPending = $proposal->docsReturnedToClient();
        // Partial submission with staging: the client may submit with at least
        // one document and keep adding more until the staff approves. Uploads
        // only reach the credit team when the client clicks "Submeter", so the
        // button enables only when there's something new to publish — a pending
        // upload, or a first submission with at least one slot the CLIENT
        // filled (which includes the CC given at creation). Slots filled only
        // by staff files ("Outros Documentos" uploads carry created_by) do not
        // count here: they'd enable "Submeter" on a process where the client
        // uploaded nothing.
        $slotSummary = $proposal->fundingDocumentSlotSummary();
        $hasPending = $proposal->hasPendingFundingUploads();
        // The Cartão de Cidadão is mandatory — block submission until each holder
        // has one (on file or uploaded).
        $ccMet = $proposal->ccRequirementMet();
        $analysisClosed = $proposal->analysisDocsClosedByStage();
        $canSubmit = !$isApproved && !$analysisClosed && $ccMet && !$awaitingRgpd
            && ($hasPending || (!$isSubmitted && $proposal->fundingClientFilledSlotCount() >= 1));

        // Per-holder identity docs (given at creation). These surface in the
        // identity slot so the client can view them. Only the holder's own type
        // counts (LF-1104, see HolderIdentity).
        $holderTypes = $holders->mapWithKeys(fn ($h) => [$h->id => \App\Support\HolderIdentity::type($h->identity_document_type)]);
        $ccIdentityByHolder = $holderIds->mapWithKeys(function ($hid) use ($identityDocs, $holderTypes) {
            $docs = ($identityDocs->get($hid) ?? collect())
                ->filter(fn ($d) => \App\Support\HolderIdentity::documentType($d) === $holderTypes[$hid]);
            return [$hid => $docs];
        })->all();

        $viewUrl = fn ($id) => route('public.docs.view', ['token' => $token, 'documentId' => $id]);

        // Map a collection of uploaded docs for one slot into the payload shape.
        //
        // review_status/review_note travel with each file so the page can mark
        // exactly which one has to be replaced. Without them the client only had
        // the note at the top of the page and had to match it to the files by
        // hand — the whole point of a devolution is telling him what to fix.
        $mapUploads = fn ($docs) => ($docs ?? collect())->map(fn ($d) => [
            'id'   => $d->id,
            'submitted' => $d->submitted_at !== null,
            'is_identity' => false,
            'cc_side' => $d->document_side ?? $d->cc_side,
            'name' => $d->name,
            'view_url' => $viewUrl($d->id),
            'uploaded_at_formatted' => $d->created_at?->format('d-m-Y H:i'),
            'review_status' => $d->review_status ?: 'pending',
            'review_note'   => $d->review_note,
            // Filed by the team through "Outros Documentos" — the page hides the
            // remove button for these (deleteUpload refuses them server-side).
            'staff_upload'  => $d->created_by !== null,
            // LF-1560 — «obtido automaticamente do portal» (o robô dos
            // portais); null para o que o cliente ou a equipa carregaram.
            'origin_label'  => $d->origin === \App\Services\PortalRobot\PortalRobotImportService::ORIGIN
                ? \App\Services\PortalRobot\PortalRobotImportService::ORIGIN_LABEL
                : null,
        ])->values()->all();

        $requiredDocsPayload = $requiredDocs->map(function ($req) use ($holders, $holderLabels, $holderTypes, $uploads, $ccIdentityByHolder, $mapUploads, $viewUrl, $token) {
            $isIdentityReq = $req->isCcSlot();
            $slots = [];
            if ($req->is_per_holder) {
                foreach ($holders as $holder) {
                    $key = $req->id . ':' . $holder->id;
                    $uploaded = $mapUploads($uploads->get($key));
                    // CC slot: show the Cartão de Cidadão given at creation as
                    // viewable/removable items (treated as already received).
                    if ($isIdentityReq) {
                        $ccItems = collect($ccIdentityByHolder[$holder->id] ?? [])->map(fn ($d) => [
                            'id' => $d->id,
                            'submitted' => true,
                            'is_identity' => true,
                            'cc_side' => $d->cc_side ?? $d->document_side,
                            'name' => $d->name,
                            'view_url' => $viewUrl($d->id),
                            'uploaded_at_formatted' => $d->created_at?->format('d-m-Y H:i'),
                            'review_status' => $d->review_status ?: 'pending',
                            'review_note'   => $d->review_note,
                            // Identity documents are stored by the team (creation form /
                            // "Outros Documentos"), so created_by is set and deleteUpload
                            // refuses them — the page must hide the remove button instead
                            // of offering a click that errors.
                            'staff_upload'  => $d->created_by !== null,
                        ])->values()->all();
                        $uploaded = array_merge($ccItems, $uploaded);
                    }
                    $slot = [
                        'holder_id'   => $holder->id,
                        'holder_name' => $holder->name,
                        'holder_label' => $holderLabels[$holder->id] ?? ($holder->first_holder ? '1º Titular' : '2º Titular'),
                        'uploaded'    => $uploaded,
                        'on_file'     => null,
                    ];
                    // LF-1104: which identity document this holder sends — the
                    // page draws frente/verso for a CC, one target otherwise.
                    if ($isIdentityReq) {
                        $slot['identity_type'] = $holderTypes[$holder->id];
                        $slot['identity_label'] = \App\Support\HolderIdentity::label($holderTypes[$holder->id]);
                    }
                    $slots[] = $slot;
                }
            } else {
                $key = $req->id . ':null';
                $slots[] = [
                    'holder_id'   => null,
                    'holder_name' => null,
                    'holder_label' => null,
                    'uploaded'    => $mapUploads($uploads->get($key)),
                    'on_file'     => null,
                ];
            }

            // LF-1104: with a holder who has no CC, the section is the identity
            // document, not «Cartão de Cidadão». A title renamed in admin stays.
            $title = $req->title;
            if ($isIdentityReq && $title === FundingRequiredDocument::CC_TITLE
                && $holders->contains(fn ($h) => !\App\Support\HolderIdentity::isCc($holderTypes[$h->id]))) {
                $title = 'Documento de identificação';
            }

            return [
                'id'            => $req->id,
                'order'         => $req->order,
                'title'         => $title,
                'subtitle'      => $req->subtitle,
                'is_required'   => $req->is_required,
                'is_per_holder' => $req->is_per_holder,
                'is_cc'         => $isIdentityReq,
                // LF-1814: a manual request (LF-1101) has a title the credit
                // manager typed; the client page keeps it in Portuguese and says so.
                'is_team_written' => $req->isExtraSlot(),
                'slots'         => $slots,
                // LF-1792 — o formulário que a gestora anexou ao pedido
                // «Outros documentos», para descarregar, assinar e devolver.
                'template_url'  => $req->isExtraSlot() && $req->template_path
                    ? route('public.docs.extra-template', ['token' => $token, 'requestId' => $req->id])
                    : null,
                'template_name' => $req->isExtraSlot() && $req->template_path ? $req->template_name : null,
            ];
        });

        return Inertia::render('Public/DocumentsRequest', [
            'token'          => $token,
            'financingType'  => $financingType,
            // Waiting on a titular's signature: the page explains itself and
            // accepts nothing until then.
            'awaitingRgpd'   => $awaitingRgpd,
            'awaitingRgpdHolders' => $pendingRgpdHolders,
            'isSubmitted'    => $isSubmitted,
            'isApproved'     => $isApproved,
            // LF-1460: fase documental terminada pela etapa — secção só de leitura.
            'analysisClosed' => $analysisClosed,
            'rejectionPending' => $rejectionPending,
            'canSubmit'      => $canSubmit,
            'hasPending'     => $hasPending,
            'ccMissing'      => !$ccMet,
            'submittedAtFormatted' => $proposal->docs_submitted_at?->format('d-m-Y H:i'),
            'approvedAtFormatted'  => $proposal->docs_approved_at?->format('d-m-Y H:i'),
            // LF-100442 — the team closed the documentation without the
            // client's "Submeter": the page must not tell him he submitted it.
            'advancedByTeam'       => FundingDocumentRequestService::advancedByTeam($proposal),
            'rejectionNote'        => $proposal->docs_last_rejection_note,
            'rejectedAtFormatted'  => $proposal->docs_last_rejection_at?->format('d-m-Y H:i'),
            'firstHolder'    => $firstHolder ? [
                'id'   => $firstHolder->id,
                'name' => $firstHolder->name,
            ] : null,
            'hasSecondHolder' => $holders->count() > 1,
            'holderCount'    => $holders->count(),
            // «titular» or «sócio-gerente», for the page's own copy.
            'holderNouns'    => $isCompany
                ? ['one' => 'sócio-gerente', 'many' => 'sócios-gerentes']
                : ['one' => 'titular', 'many' => 'titulares'],
            'requiredDocuments' => $requiredDocsPayload,
            // LF-1460 — secção «Imóvel»: só existe depois de o pedido sair.
            'propertyRequest' => self::propertyRequestPayload($proposal, $viewUrl),
            // LF-1560 (fatia 2) — «Obter automaticamente» das Finanças / SS.
            // null com a flag desligada ou o serviço por configurar.
            'portalRobot' => self::portalRobotPayload($proposal, $holders, $holderLabels),
        ]);
    }

    /**
     * LF-1560 (fatia 2) — o que a página oferece obter automaticamente (por
     * titular e portal, só o que está pedido, aberto e vazio) e as sessões
     * das últimas 24 h (para retomar uma aberta e mostrar o que falhou).
     */
    private static function portalRobotPayload(Proposal $proposal, $holders, $holderLabels): ?array
    {
        if (! \App\Services\PortalRobot\PortalRobotSessionService::available()) {
            return null;
        }
        $service = \App\Services\PortalRobot\PortalRobotSessionService::class;
        $offer = $service::offer($proposal);
        $offers = [];
        foreach ($holders as $holder) {
            foreach ($service::PORTALS as $portal) {
                $docs = $offer[$holder->id][$portal] ?? [];
                if ($docs === []) {
                    continue;
                }
                $offers[] = [
                    'holder_id'    => $holder->id,
                    'holder_label' => $holderLabels[$holder->id] ?? null,
                    'holder_name'  => $holder->name,
                    'portal'       => $portal,
                    'portal_label' => $service::PORTAL_LABELS[$portal],
                    'docs'         => array_map(fn ($d) => [
                        'doc'   => $d,
                        'label' => \App\Services\PortalRobot\PortalRobotImportService::DOC_LABELS[$d] ?? $d,
                    ], $docs),
                ];
            }
        }
        $sessions = $service::pageSessions($proposal);

        return ($offers === [] && $sessions === []) ? null : [
            'offers'   => $offers,
            // sem uuid (MED-1): a página só conhece a sessão que ela própria abriu
            'sessions' => $sessions,
            'consent'  => ['version' => $service::CONSENT_VERSION, 'text' => $service::CONSENT_TEXT],
        ];
    }

    /**
     * LF-1460 — a secção «Imóvel» da página: as linhas da lista com os
     * ficheiros que o cliente já carregou, e se pode carregar agora (as
     * mesmas guardas do upload). null enquanto o pedido não tiver saído.
     */
    private static function propertyRequestPayload(Proposal $proposal, callable $viewUrl): ?array
    {
        if ($proposal->property_docs_requested_at === null) {
            return null;
        }

        $refusal = PropertyDocumentRequestService::pageRefusal($proposal);

        return [
            'canUpload'            => $refusal === null,
            'refusal'              => $refusal,
            'requestedAtFormatted' => $proposal->property_docs_requested_at->format('d-m-Y'),
            'submittedAtFormatted' => $proposal->property_docs_submitted_at?->format('d-m-Y H:i'),
            'bankName'             => $proposal->selected_bank_name,
            'slots'                => collect(PropertyDocumentRequestService::slotStates($proposal))->map(fn ($state) => [
                'id'          => $state['slot']->id,
                'title'       => $state['slot']->title,
                'subtitle'    => $state['slot']->subtitle,
                'is_required' => (bool) $state['slot']->is_required,
                'uploaded'    => $state['files']->map(fn ($d) => [
                    'id'                    => $d->id,
                    'submitted'             => true,
                    'is_identity'           => false,
                    'name'                  => $d->name,
                    'view_url'              => $viewUrl($d->id),
                    'uploaded_at_formatted' => $d->created_at?->format('d-m-Y H:i'),
                    // 'approved' = já seguiu para o banco: a página fecha-o.
                    'review_status'         => $d->review_status ?: 'pending',
                    'review_note'           => null,
                    'staff_upload'          => $d->created_by !== null,
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    /**
     * The titulares the page is waiting on, written out for the client
     * ("Maria Santos" / "Maria Santos e João Silva").
     */
    private static function holderList(Proposal $proposal): string
    {
        $names = $proposal->pendingRgpdHolderNames();

        if (count($names) <= 1) {
            return $names[0] ?? __('um dos titulares');
        }

        return __(':list e :last', ['list' => implode(', ', array_slice($names, 0, -1)), 'last' => end($names)]);
    }

    /**
     * Serve one of the client's own documents inline (open in a new tab) for the
     * public docs page. Access is the token; we only serve documents that belong
     * to this proposal — its required-doc slot uploads, or identity documents of
     * one of its holders (so the client can see/check the CC they provided).
     */
    public function viewDocument(string $token, int $documentId)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);
        // LF-100551: processo fechado não serve documento nenhum — 404 antes de
        // procurar o ficheiro, como a retirada do RGPD acima. Quem explica é a
        // página do link, não o separador que abre o PDF.
        if (self::isClosed($proposal)) {
            abort(404);
        }
        $proposal->loadProposalDetails();
        $holderIds = $proposal->proposalDetails?->accountHolders()->pluck('id') ?? collect();

        $document = Document::where('id', $documentId)
            ->where(function ($q) use ($proposal, $holderIds) {
                // A required-doc slot upload tied to this proposal...
                $q->where(fn ($s) => $s->where('proposal_id', $proposal->id)
                        ->whereNotNull('funding_required_document_id'))
                  // ...or a sensitive identity document of one of its holders.
                  ->orWhere(fn ($s) => $s->whereIn('account_holder_id', $holderIds)
                        ->where('is_sensitive', true));
            })
            ->firstOrFail();

        try {
            $fileData = DocumentStorageService::getFileStream($document);
        } catch (\Throwable $e) {
            Log::error('Public document view error', ['document_id' => $documentId, 'error' => $e->getMessage()]);
            abort(404);
        }

        return response()->stream(function () use ($fileData) {
            echo $fileData['contents'];
        }, 200, [
            'Content-Type'           => $fileData['mime_type'],
            'Content-Length'         => strlen($fileData['contents']),
            'Content-Disposition'    => 'inline; filename="' . addslashes($document->name) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /**
     * LF-1792 — «Descarregar formulário»: o ficheiro que a gestora anexou a
     * um pedido «Outros documentos». O acesso é o token, com as mesmas portas
     * fechadas que o viewDocument() (retirada RGPD, processo fechado), e o
     * pedido tem de ser DESTE processo: o id de um pedido de outro processo é
     * um 404, como um id que não existe.
     */
    public function downloadExtraTemplate(string $token, int $requestId)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);
        if (self::isClosed($proposal)) {
            abort(404);
        }

        $extra = FundingRequiredDocument::query()->extrasFor($proposal->id)
            ->whereNotNull('template_path')
            ->findOrFail($requestId);

        return \App\Services\FundingExtraDocumentRequestService::templateDownload($extra);
    }

    /**
     * Handle a single file upload for one required-doc slot.
     */
    public function upload(Request $request, string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);

        // LF-1460 — a secção «Imóvel» é outro pedido, com as suas guardas: o
        // processo já tem a documentação da análise aprovada quando o banco é
        // escolhido, e isso não pode fechar esta secção.
        $slotId = $request->input('required_document_id');
        if (is_numeric($slotId) && ($slot = FundingRequiredDocument::find((int) $slotId)) && $slot->isPropertySlot()) {
            return $this->uploadProperty($request, $proposal, $slot, $token);
        }

        // Num processo fechado também não se aceitam ficheiros novos (dados
        // sensíveis que ninguém vai rever). Apagar continua permitido.
        if ($closed = self::closedRequestRefusal($proposal, 'file')) {
            return $closed;
        }
        if ($closed = self::analysisClosedRefusal($proposal)) {
            return $closed;
        }

        // The link stays editable until approval — partial submissions don't lock
        // it, so the client can keep adding documents across visits.
        if ($proposal->docs_approved_at !== null) {
            return self::backToRequest()->withErrors(['file' => __('A documentação já foi aprovada. Não é possível alterar.')]);
        }

        // No document is accepted while a titular has not consented to having
        // his data processed — see show(). Deleting stays allowed below:
        // removing data never needs consent.
        if ($proposal->documentsBlockedByPendingRgpd()) {
            return self::backToRequest()->withErrors([
                'file' => __('Ainda falta a assinatura do RGPD de :holders. Assim que estiver assinada, podes voltar a carregar documentos.', ['holders' => self::holderList($proposal)]),
            ]);
        }

        // O titular tem de ser DESTE processo. `exists:account_holders,id`
        // sozinho aceitava o id de um titular de qualquer outra proposta: esta
        // rota é pública (o token é o acesso) e o serviço grava o valor tal e
        // qual em documents.account_holder_id, pelo que um id alheio arquivava
        // o ficheiro na pasta de outro cliente — e passava a ser servido a esse
        // cliente, que viewDocument() autoriza por titular. viewDocument() e
        // deleteUpload() já faziam este scope; o upload era o que faltava.
        $proposal->loadProposalDetails();
        $holderIds = $proposal->proposalDetails?->accountHolders()->pluck('id')->all() ?? [];

        $validated = self::validateForRequest($request, [
            'required_document_id' => 'required|integer|exists:funding_required_documents,id',
            'account_holder_id'    => [
                'nullable',
                'integer',
                \Illuminate\Validation\Rule::in($holderIds),
            ],
            'cc_side'              => 'nullable|in:front,back',
            'file'                 => 'required|file|mimes:pdf,jpg,jpeg,png|max:' . self::UPLOAD_MAX_KB, // 16MB
        ], [
            'file.max' => __('O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.'),
            // LF-1934 (1): a frase da página do proprietário, não a regra técnica.
            'file.mimes' => __(self::FILE_TYPE_MESSAGE),
            'account_holder_id.in' => __('Titular inválido para este processo.'),
        ]);

        $requiredDoc = FundingRequiredDocument::findOrFail($validated['required_document_id']);

        // LF-100480: o slot tem de ser DESTE processo (o tipo de financiamento
        // dele, com a mesma lista de recurso da página), e um slot por titular
        // exige o titular. Antes aceitava-se um slot de outro tipo (o ficheiro
        // ficava arquivado fora do ciclo de validação) ou um CC sem titular.
        $financingType = (string) ($proposal->proposalDetails?->financing_type ?? '');
        $slotIds = \App\Support\FundingDocumentsMode::rowsForProposal($financingType, $proposal->id)->pluck('id');
        if (! $slotIds->contains($requiredDoc->id)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'required_document_id' => __('Este documento não faz parte do pedido deste processo.'),
            ]);
        }
        if (($requiredDoc->is_per_holder || $requiredDoc->isCcSlot()) && empty($validated['account_holder_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'account_holder_id' => __('Indica de que titular é este documento.'),
            ]);
        }

        // LF-1104: o pedido do CC é o do documento de identificação do titular.
        // Um titular com passaporte / título de residência / outro carrega um
        // documento único desse tipo (sem lado), gravado com o tipo: nunca é
        // lido como CC (nem pela leitura do CC, que só aceita CCs).
        $identityType = $requiredDoc->isCcSlot()
            ? \App\Support\HolderIdentity::type(\App\Models\AccountHolder::whereKey($validated['account_holder_id'])->value('identity_document_type'))
            : null;
        if ($identityType !== null && !\App\Support\HolderIdentity::isCc($identityType)) {
            $validated['cc_side'] = null;
        } else {
            $identityType = null;
        }

        return self::underRgpdLock($proposal, $token, function (Proposal $locked) use ($request, $requiredDoc, $validated, $identityType) {
            // Relido debaixo do bloqueio, como no deleteUpload: o processo pode
            // ter sido encerrado entre a verificação acima e este ponto.
            if ($closed = self::closedRequestRefusal($locked, 'file')) {
                return $closed;
            }
            if ($closed = self::analysisClosedRefusal($locked)) {
                return $closed;
            }
            // Relido debaixo do bloqueio: a aprovação pode ter entrado depois
            // da verificação acima.
            if ($locked->docs_approved_at !== null) {
                return self::backToRequest()->withErrors(['file' => __('A documentação já foi aprovada. Não é possível alterar.')]);
            }
            // O mesmo para o RGPD: um 2.º titular acrescentado a meio do pedido
            // ainda não consentiu.
            if ($locked->documentsBlockedByPendingRgpd()) {
                return self::backToRequest()->withErrors([
                    'file' => __('Ainda falta a assinatura do RGPD de :holders. Assim que estiver assinada, podes voltar a carregar documentos.', ['holders' => self::holderList($locked)]),
                ]);
            }

            try {
                FundingDocumentRequestService::storeUploadedDocument(
                    $request->file('file'),
                    $locked,
                    $requiredDoc,
                    $validated['account_holder_id'] ?? null,
                    $validated['cc_side'] ?? null,
                    $identityType
                );
            } catch (\Throwable $e) {
                Log::error('Failed to store funding document upload', [
                    'proposal_id'  => $locked->id,
                    'required_doc' => $requiredDoc->id,
                    'error'        => $e->getMessage(),
                ]);
                return self::backToRequest()->withErrors(['file' => __('Falha ao guardar o ficheiro. Tenta novamente.')]);
            }

            // Note: no auto-submit. The client must explicitly click "Submeter
            // documentos" via submit() below — that's what triggers staff review.
            return self::backToRequest();
        });
    }

    /**
     * LF-1460 — um ficheiro para uma linha da secção «Imóvel». As mesmas
     * guardas da página (retirada → 404 antes daqui; fechado; RGPD pendente),
     * relidas debaixo do bloqueio do processo; nunca toca no ciclo da análise.
     */
    private function uploadProperty(Request $request, Proposal $proposal, FundingRequiredDocument $slot, string $token)
    {
        if ($refusal = PropertyDocumentRequestService::pageRefusal($proposal)) {
            return self::backToRequest()->withErrors(['file' => $refusal]);
        }

        self::validateForRequest($request, [
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:' . self::UPLOAD_MAX_KB, // 16MB
        ], [
            'file.max' => __('O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.'),
            'file.mimes' => __(self::FILE_TYPE_MESSAGE),
        ]);

        return self::underRgpdLock($proposal, $token, function (Proposal $locked) use ($request, $slot) {
            if ($refusal = PropertyDocumentRequestService::pageRefusal($locked)) {
                return self::backToRequest()->withErrors(['file' => $refusal]);
            }

            try {
                PropertyDocumentRequestService::storeUpload($request->file('file'), $locked, $slot);
            } catch (\Throwable $e) {
                Log::error('Failed to store property document upload', [
                    'proposal_id'  => $locked->id,
                    'required_doc' => $slot->id,
                    'error'        => $e->getMessage(),
                ]);

                return self::backToRequest()->withErrors(['file' => __('Falha ao guardar o ficheiro. Tenta novamente.')]);
            }

            return self::backToRequest();
        });
    }

    /**
     * LF-1460 — «Enviar à gestora» da secção «Imóvel»: regista e avisa a
     * equipa. Não muda a etapa nem toca em docs_submitted_at/docs_approved_at.
     */
    public function submitProperty(string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);

        if ($refusal = PropertyDocumentRequestService::pageRefusal($proposal)) {
            return self::backToRequest()->withErrors(['property_submit' => $refusal]);
        }

        return self::underRgpdLock($proposal, $token, function (Proposal $locked) {
            if ($refusal = PropertyDocumentRequestService::pageRefusal($locked)) {
                return self::backToRequest()->withErrors(['property_submit' => $refusal]);
            }
            if (! PropertyDocumentRequestService::submit($locked)) {
                return self::backToRequest()->withErrors(['property_submit' => __('Carrega pelo menos 1 documento do imóvel para poderes enviar.')]);
            }

            return self::backToRequest();
        });
    }

    /**
     * Remove one of the files the client uploaded into a slot. Only allowed
     * while the documentation hasn't been submitted/approved, and only for
     * funding-required documents belonging to this proposal.
     */
    public function deleteUpload(Request $request, string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);
        // LF-100551: o `analysisClosedRefusal()` não cobre as etapas fechadas
        // (o `stageIsPastDocsRequested()` exclui-as), e um processo cancelado
        // pelo prazo documental nunca teve `docs_approved_at`: o link antigo
        // apagava os ficheiros — o CC incluído — de um processo encerrado.
        if ($closed = self::closedRequestRefusal($proposal, 'file')) {
            return $closed;
        }

        // LF-1460 — um ficheiro da secção «Imóvel» segue as guardas dessa
        // secção, não a aprovação da análise.
        $propertyDoc = is_numeric($request->input('document_id'))
            ? Document::where('id', (int) $request->input('document_id'))
                ->where('proposal_id', $proposal->id)
                ->whereIn('funding_required_document_id', FundingRequiredDocument::query()->propertySlots()->select('id'))
                ->first()
            : null;
        if ($propertyDoc) {
            if ($refusal = PropertyDocumentRequestService::pageRefusal($proposal)) {
                return self::backToRequest()->withErrors(['file' => $refusal]);
            }
            if ($refusal = PropertyDocumentRequestService::clientDeleteRefusal($propertyDoc)) {
                return self::backToRequest()->withErrors(['file' => $refusal]);
            }

            return self::underRgpdLock($proposal, $token, function (Proposal $locked) use ($propertyDoc) {
                if ($refusal = PropertyDocumentRequestService::pageRefusal($locked)) {
                    return self::backToRequest()->withErrors(['file' => $refusal]);
                }
                $current = Document::whereKey($propertyDoc->id)->lockForUpdate()->first();
                if (! $current || ($refusal = PropertyDocumentRequestService::clientDeleteRefusal($current)) !== null) {
                    return self::backToRequest()->withErrors(['file' => $refusal ?? __('Documento não encontrado.')]);
                }
                // LF-100724 — o disco recusou: o ficheiro continua lá, não se diz que saiu.
                if (! DocumentStorageService::deleteDocument($current)) {
                    return self::backToRequest()->withErrors(['file' => __('Não foi possível apagar o ficheiro. Tente novamente; se voltar a acontecer, contacte o suporte.')]);
                }

                return self::backToRequest();
            });
        }

        // Editable until approval (partial submissions don't lock the link).
        if ($proposal->docs_approved_at !== null) {
            return self::backToRequest()->withErrors(['file' => __('A documentação já foi aprovada. Não é possível alterar.')]);
        }
        if ($closed = self::analysisClosedRefusal($proposal)) {
            return $closed;
        }

        $validated = self::validateForRequest($request, [
            'document_id' => 'required|integer|exists:documents,id',
        ]);

        $proposal->loadProposalDetails();
        $holderIds = $proposal->proposalDetails?->accountHolders()->pluck('id') ?? collect();

        // The client may remove either a slot upload of this proposal, or a
        // Cartão de Cidadão identity document of one of its holders (so they can
        // replace it). Passport / título de residência are NOT removable here.
        $document = Document::where('id', $validated['document_id'])
            ->where(function ($q) use ($proposal, $holderIds) {
                $q->where(fn ($s) => $s->where('proposal_id', $proposal->id)
                        ->whereNotNull('funding_required_document_id'))
                  ->orWhere(fn ($s) => $s->whereIn('account_holder_id', $holderIds)
                        ->where('document_type', 'cc')
                        ->where('is_sensitive', true)
                        ->where(fn ($i) => $i->where('identity_document_type', 'cc')->orWhereNull('identity_document_type')));
            })
            ->first();

        if (!$document) {
            return self::backToRequest()->withErrors(['file' => __('Documento não encontrado.')]);
        }

        $refusal = self::deleteRefusal($document);
        if ($refusal !== null) {
            return self::backToRequest()->withErrors(['file' => $refusal]);
        }

        // Relido debaixo do bloqueio do processo — o mesmo que a aprovação e o
        // «Avançar sem submissão» (LF-100442) tomam: sem isto, um CC que a
        // gestora validou entre a leitura acima e o apagamento era apagado de
        // um processo já aprovado, sem ninguém saber.
        return self::underRgpdLock($proposal, $token, function (Proposal $locked) use ($document) {
            if ($closed = self::closedRequestRefusal($locked, 'file')) {
                return $closed;
            }
            if ($closed = self::analysisClosedRefusal($locked)) {
                return $closed;
            }
            if ($locked->docs_approved_at !== null) {
                return self::backToRequest()->withErrors(['file' => __('A documentação já foi aprovada. Não é possível alterar.')]);
            }

            $current = Document::whereKey($document->id)->lockForUpdate()->first();
            if (!$current) {
                return self::backToRequest()->withErrors(['file' => __('Documento não encontrado.')]);
            }
            $refusal = self::deleteRefusal($current);
            if ($refusal !== null) {
                return self::backToRequest()->withErrors(['file' => $refusal]);
            }

            // LF-100724 — o disco recusou: o ficheiro continua lá, não se diz que saiu.
            if (! DocumentStorageService::deleteDocument($current)) {
                return self::backToRequest()->withErrors(['file' => __('Não foi possível apagar o ficheiro. Tente novamente; se voltar a acontecer, contacte o suporte.')]);
            }

            return self::backToRequest();
        });
    }

    /** Porque é que o cliente não pode apagar este documento, ou null se pode. */
    private static function deleteRefusal(Document $document): ?string
    {
        // A document the credit team has already approved is a decision taken on
        // this side: removing it here is a hard delete, the slot would go back to
        // "Não submetido" and nobody would be told. Rejected ones stay removable
        // on purpose — replacing them is exactly what the client was asked to do.
        if ($document->review_status === 'approved') {
            return __('Este ficheiro já está em análise pela nossa equipa e não pode ser removido. Se precisares de enviar outra versão, usa «Adicionar mais».');
        }

        // Same protection for a file the team filed through "Outros Documentos"
        // (created_by set): it is implicitly validated — the client emailed it to
        // the GC in the first place (client decision 19/08) — so letting the
        // client hard-delete it here would silently undo the team's work and
        // reopen the slot in the reminders.
        if ($document->created_by !== null) {
            return __('Este ficheiro foi adicionado pela nossa equipa e não pode ser removido aqui. Se não corresponder ao pedido, fala com o teu consultor.');
        }

        return null;
    }

    /**
     * Client explicitly submits the documentation for staff validation.
     * Validates that every required slot is filled, then hands off to the
     * service which records the submission timestamp and notifies staff.
     */
    public function submit(string $token)
    {
        $proposal = Proposal::where('docs_request_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);

        if ($closed = self::closedRequestRefusal($proposal)) {
            return $closed;
        }
        if ($closed = self::analysisClosedRefusal($proposal, 'submit')) {
            return $closed;
        }

        if ($proposal->docs_approved_at) {
            return self::backToRequest()->withErrors(['submit' => __('A documentação já foi aprovada.')]);
        }
        // Nothing is published to the credit team while a titular is still
        // without RGPD. Without this the client could complete the whole
        // documentation phase — and drag the process to "Documentos em
        // validação" — with a titular who never consented, walking straight
        // past the staff-side stage gate.
        if ($proposal->documentsBlockedByPendingRgpd()) {
            return self::backToRequest()->withErrors([
                'submit' => __('Ainda falta a assinatura do RGPD de :holders. Assim que estiver assinada, podes submeter a documentação.', ['holders' => self::holderList($proposal)]),
            ]);
        }
        // The Cartão de Cidadão is mandatory for every holder.
        if (!$proposal->ccRequirementMet()) {
            return self::backToRequest()->withErrors(['submit' => __('É obrigatório o documento de identificação de cada titular para submeter (do Cartão de Cidadão, a frente e o verso).')]);
        }
        // Partial submission with staging: needs at least one document, and
        // there must be something new to publish (a pending upload, or a first
        // submission). Re-submitting after adding more re-notifies the GC.
        $hasContent = $proposal->hasPendingFundingUploads()
            || (!$proposal->docs_submitted_at && $proposal->fundingDocumentSlotSummary()['filled'] >= 1);
        if (!$hasContent) {
            return self::backToRequest()->withErrors(['submit' => __('Não há documentos novos para submeter. Carrega pelo menos 1 documento.')]);
        }

        return self::underRgpdLock($proposal, $token, function (Proposal $locked) {
            // LF-100442: a gestão pode ter avançado a documentação (aprovando-a)
            // entre a leitura do início do pedido e este bloqueio. Com a cópia
            // antiga, o submitForReview() via docs_approved_at vazio e voltava a
            // pôr o processo em «Documentos em validação», com a aprovação já
            // gravada, uma linha «Cliente submeteu» e a GC notificada.
            if ($closed = self::closedRequestRefusal($locked)) {
                return $closed;
            }
            if ($closed = self::analysisClosedRefusal($locked, 'submit')) {
                return $closed;
            }
            if ($locked->docs_approved_at) {
                return self::backToRequest()->withErrors(['submit' => __('A documentação já foi aprovada.')]);
            }
            if ($locked->documentsBlockedByPendingRgpd()) {
                return self::backToRequest()->withErrors([
                    'submit' => __('Ainda falta a assinatura do RGPD de :holders. Assim que estiver assinada, podes submeter a documentação.', ['holders' => self::holderList($locked)]),
                ]);
            }

            FundingDocumentRequestService::submitForReview($locked);

            return self::backToRequest();
        });
    }
}
