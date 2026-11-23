<?php

namespace App\Services;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Support\FinancingType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * LF-1460 — pedido ao cliente dos documentos do imóvel para a avaliação
 * bancária (Liliana, 02/10/2026: «quando seleciona o banco deve receber um mail
 * com a documentação necessária para o pedido de avaliação»).
 *
 * Um SEGUNDO pedido de documentos, ao lado do da análise, e de propósito
 * separado dele:
 *  - nunca toca no ciclo `docs_*` (token à parte, o token é o MESMO; mas
 *    submissão, aprovação, janela de 30 dias e cancelamento automático são da
 *    análise) nem na etapa — a gestora marca «Avaliação pedida em <data>»
 *    dentro de «Banco Selecionado», sem etapa nova (Q2);
 *  - a lista vive em `funding_required_documents` (kind 'imovel', tipo '*'),
 *    editável em Administração → Documentos Exigidos;
 *  - o cliente usa a MESMA página por token (`/docs/{token}`), secção «Imóvel»,
 *    com as mesmas guardas (RGPD, processo fechado, retirada → 404);
 *  - o que ele carrega entra nos documentos do processo e fica logo visível à
 *    equipa (não há validação: a gestora junta tudo e envia ao banco), pronto
 *    a anexar em «Comunicação com os Bancos» e no email ao cliente (LF-1459).
 *
 * Disparo (Q1): automático quando o cliente escolhe o banco na página pública,
 * com um interruptor em Administração para o pôr manual; a gestora pode sempre
 * pedir / reenviar à mão. Todo o email passa por Definições de Email
 * (EmailNotificationService), nunca por um Mail::send directo.
 *
 * Partes reaproveitadas do PR #220 (LF-275, agosto, nunca fundido): a forma do
 * serviço (espelho do FundingDocumentRequestService::dispatch, flag de envio
 * falhado, linha de histórico «enviado»/«reenviado») e o email.
 */
class PropertyDocumentRequestService
{
    /** Administração → Documentos Exigidos: pedir automaticamente na escolha do banco. */
    public const AUTO_SETTING_KEY = 'funding_property_docs_auto_request';

    /** O lembrete automático sai uma vez, ao 30.º dia de calendário depois do pedido. */
    public const REMINDER_DAY = 30;

    public static function autoRequestEnabled(): bool
    {
        return (bool) GeneralSetting::getValue(self::AUTO_SETTING_KEY, true);
    }

    /** A lista dos documentos do imóvel, pela ordem do ecrã. */
    public static function slots(): Collection
    {
        return FundingRequiredDocument::query()->propertySlots()->get();
    }

    /**
     * Porque é que este processo NÃO pode receber o pedido (ou um lembrete);
     * null = pode. As mesmas guardas servem o disparo automático, o botão da
     * gestora e o lembrete — e o servidor diz ao ecrã se o botão existe a partir
     * daqui, para o botão e a rota não poderem divergir (a nota LOW do LF-1461).
     */
    public static function requestRefusal(Proposal $proposal): ?string
    {
        if ((int) $proposal->business_sector_id !== 2) {
            return 'Só os processos de crédito têm pedido de documentos do imóvel.';
        }
        if (in_array($proposal->stage, Proposal::CLOSED_STAGES, true)) {
            return 'O processo está fechado (' . $proposal->stage . '): não se pede nada ao cliente.';
        }
        if ($proposal->rgpdWithdrawn() || $proposal->documentsBlockedByPendingRgpd()) {
            return 'O RGPD não está aceite por todos os titulares — não é possível contactar o cliente.';
        }

        // Revisão B, ronda 3: com a avaliação pedida ou o processo para lá de
        // «Banco Selecionado», pedir (ou reenviar) os documentos do imóvel ao
        // cliente já não faz sentido — o mesmo critério do lembrete.
        if ($proposal->property_valuation_requested_at !== null) {
            return 'A avaliação já foi pedida ao banco — não se pede nada ao cliente.';
        }
        if (Proposal::stageIsAfter($proposal->stage, 'Banco Selecionado')) {
            return 'O processo já passou de «Banco Selecionado» — não se pede nada ao cliente.';
        }

        $proposal->loadProposalDetails();
        $type = $proposal->proposalDetails?->financing_type;
        if (! FinancingType::involvesProperty($type)) {
            return 'Este tipo de financiamento (' . FinancingType::label($type) . ') não tem imóvel a avaliar.';
        }
        // Has a property, but nothing is asked of the client while the type's
        // documents are paused on Documentos Exigidos.
        if (\App\Support\FundingDocumentsMode::paused($type)) {
            return 'O pedido de documentos do «' . FinancingType::label($type) . '» está em pausa (Administração → Documentos Exigidos).';
        }
        if (! FundingRequiredDocument::query()->propertySlots()->exists()) {
            return 'A lista dos documentos do imóvel está vazia (Administração → Documentos Exigidos).';
        }
        if (! self::firstHolder($proposal)) {
            return 'O processo não tem titular a quem pedir os documentos.';
        }

        return null;
    }

    /**
     * O gancho da escolha do banco (BankChoiceController::choose). Idempotente:
     * só o PRIMEIRO pedido sai daqui — a reivindicação é atómica sobre
     * `property_docs_requested_at` null, por isso dois pedidos simultâneos não
     * mandam dois emails. Um reenvio é sempre uma decisão da gestora.
     */
    public static function onBankChosen(Proposal $proposal): void
    {
        if (! self::autoRequestEnabled()) {
            return;
        }

        $proposal = $proposal->fresh();
        if (! $proposal || $proposal->property_docs_requested_at !== null) {
            return;
        }

        if (($refusal = self::requestRefusal($proposal)) !== null) {
            Log::info('Pedido automático dos documentos do imóvel não enviado', [
                'proposal_id' => $proposal->id,
                'reason'      => $refusal,
            ]);

            return;
        }

        $claimed = Proposal::whereKey($proposal->id)
            ->whereNull('property_docs_requested_at')
            ->update(['property_docs_requested_at' => now()]);
        if ($claimed !== 1) {
            return;
        }

        self::dispatch($proposal->fresh(), null, $whatsapp, true);
    }

    /**
     * Envia (ou reenvia) o pedido ao 1.º titular: email + WhatsApp quando há
     * consentimento. Devolve o resultado do EMAIL; o WhatsApp volta no
     * parâmetro por referência, como no pedido da análise.
     *
     * Escreve só as colunas `property_*`: nem a etapa, nem `docs_*`.
     */
    public static function dispatch(Proposal $proposal, ?User $by = null, &$whatsapp = null, bool $automatic = false): bool
    {
        $whatsapp = null;
        if (($refusal = self::requestRefusal($proposal)) !== null) {
            Log::warning('Pedido dos documentos do imóvel recusado', ['proposal_id' => $proposal->id, 'reason' => $refusal]);

            return false;
        }

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $firstHolder = self::firstHolder($proposal);

        // O automático já carimbou a data na reivindicação; um envio da gestora
        // é reenvio quando já houve um antes.
        $isResend = ! $automatic && $proposal->property_docs_requested_at !== null;

        // O mesmo link dos documentos da análise. Um processo antigo que chegou
        // aqui sem token (antes do pedido online) ganha um agora — o ciclo
        // docs_* continua por iniciar, só o link passa a existir.
        if (empty($proposal->docs_request_token)) {
            $proposal->docs_request_token = FundingDocumentRequestService::generateUniqueToken();
        }
        $proposal->property_docs_requested_at = now();

        $uploadUrl = \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token]);
        $slots = self::slots();

        $emailSent = EmailNotificationService::send(
            'funding_property_documents_request',
            [
                'client_name'       => $firstHolder->name,
                'financing_type'    => $details?->financing_type,
                'bank_name'         => $proposal->selected_bank_name,
                'proposal_id'       => $proposal->id,
                'upload_url'        => $uploadUrl,
                'documents'         => $slots->map(fn (FundingRequiredDocument $d) => [
                    'title'       => $d->title,
                    'subtitle'    => $d->subtitle,
                    'is_required' => (bool) $d->is_required,
                ])->values()->all(),
                'rgpd_withdraw_url' => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
            ],
            $proposal,
            $firstHolder->email
        );

        $proposal->property_docs_request_send_failed = ! $emailSent;
        $proposal->save();

        $label = WhatsAppService::processLabel(FinancingType::labelOrGeneric($details?->financing_type), $proposal);
        $whatsapp = WhatsAppService::sendToHolder(
            $firstHolder,
            $proposal,
            'funding_property_documents_request',
            [$firstHolder->name, $label, $uploadUrl],
            // {{1}} nome, {{2}} processo, {{3}} link; termina numa palavra
            // porque a Meta recusa um template que acabe numa variável.
            "Olá {$firstHolder->name}, para o banco pedir a avaliação do imóvel do seu processo de {$label} no Grupo L&F, precisamos dos documentos do imóvel. Envie aqui: {$uploadUrl} Obrigado.",
        );

        self::history($proposal, $by, $automatic
            ? 'Pedido de documentos do imóvel enviado ao cliente (automático, na escolha do banco).'
            : ($isResend
                ? 'Pedido de documentos do imóvel reenviado ao cliente por ' . ($by?->name ?? 'utilizador desconhecido') . '.'
                : 'Pedido de documentos do imóvel enviado ao cliente por ' . ($by?->name ?? 'utilizador desconhecido') . '.'));

        if (! $emailSent) {
            Log::warning('Pedido dos documentos do imóvel: email NÃO enviado — flag levantada', ['proposal_id' => $proposal->id]);
        }

        return $emailSent;
    }

    /**
     * Porque é que a página por token não aceita (agora) ficheiros na secção
     * «Imóvel»; null = aceita. A retirada do RGPD é um 404 no controlador, antes
     * disto, como no resto da página.
     */
    public static function pageRefusal(Proposal $proposal): ?string
    {
        if ($proposal->property_docs_requested_at === null) {
            return __('Ainda não te pedimos os documentos do imóvel.');
        }
        if (in_array($proposal->stage, Proposal::CLOSED_STAGES, true)) {
            return __('Este pedido já foi encerrado. Se precisares de ajuda, fala com o teu consultor.');
        }
        if ($proposal->documentsBlockedByPendingRgpd()) {
            return __('Ainda falta a assinatura do RGPD de um dos titulares. Assim que estiver assinada, podes voltar a carregar documentos.');
        }

        return null;
    }

    /**
     * Guarda um ficheiro do cliente numa linha do imóvel. Mesmo armazenamento
     * (cifrado, disco privado) que os documentos da análise, mas publicado de
     * imediato: este pedido não tem a fase «por submeter» nem validação.
     */
    public static function storeUpload(UploadedFile $file, Proposal $proposal, FundingRequiredDocument $slot): Document
    {
        $document = FundingDocumentRequestService::storeUploadedDocument($file, $proposal, $slot, null);
        $document->forceFill(['submitted_at' => now()])->save();

        return $document;
    }

    /**
     * Cada linha da lista com os ficheiros que tem (não expurgados). Os
     * ficheiros pertencem ao processo, não a um titular.
     *
     * @return array<int, array{slot: FundingRequiredDocument, files: Collection}>
     */
    public static function slotStates(Proposal $proposal): array
    {
        $slots = self::slots();
        $files = Document::where('proposal_id', $proposal->id)
            ->whereIn('funding_required_document_id', $slots->pluck('id'))
            ->whereNull('purged_at')
            ->orderBy('id')
            ->get()
            ->groupBy('funding_required_document_id');

        return $slots->map(fn (FundingRequiredDocument $slot) => [
            'slot'  => $slot,
            'files' => $files->get($slot->id, collect())->values(),
        ])->values()->all();
    }

    /** Títulos das linhas obrigatórias ainda sem ficheiro. */
    public static function missingRequired(Proposal $proposal): array
    {
        return collect(self::slotStates($proposal))
            ->filter(fn ($s) => $s['slot']->is_required && $s['files']->isEmpty())
            ->map(fn ($s) => $s['slot']->title)
            ->values()
            ->all();
    }

    /**
     * O cliente carregou em «Enviar à gestora». Não muda a etapa nem o ciclo da
     * análise; regista, avisa a equipa (Definições de Email) e devolve false
     * quando não há nada carregado.
     */
    public static function submit(Proposal $proposal): bool
    {
        $states = collect(self::slotStates($proposal));
        $filled = $states->filter(fn ($s) => $s['files']->isNotEmpty())->count();
        if ($filled < 1) {
            return false;
        }

        $required = $states->filter(fn ($s) => $s['slot']->is_required);
        $requiredFilled = $required->filter(fn ($s) => $s['files']->isNotEmpty())->count();
        $missing = $required->filter(fn ($s) => $s['files']->isEmpty())->map(fn ($s) => $s['slot']->title)->values()->all();

        $proposal->property_docs_submitted_at = now();
        $proposal->save();

        self::history($proposal, null, "Cliente enviou os documentos do imóvel ({$requiredFilled}/{$required->count()} obrigatórios).");

        try {
            EmailNotificationService::send('funding_property_documents_submitted', [
                'proposal_id'            => $proposal->id,
                'proposal_number'        => $proposal->number,
                'client_name'            => self::firstHolder($proposal)?->name,
                'bank_name'              => $proposal->selected_bank_name,
                'submitted_at_formatted' => $proposal->property_docs_submitted_at->format('d-m-Y H:i'),
                'documents_count'        => $requiredFilled,
                'documents_total'        => $required->count(),
                'missing_documents'      => $missing,
                'proposal_detail_url'    => url("/processos/detalhe/{$proposal->detailKey()}"),
            ], $proposal);
        } catch (\Throwable $e) {
            Log::warning('Falha ao avisar a equipa dos documentos do imóvel', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    /**
     * Porque é que não se pode lembrar o cliente; null = pode. Partilhado pelo
     * cron, pela rota «Lembrar cliente» e pela flag `can_remind` do ecrã.
     */
    public static function remindRefusal(Proposal $proposal): ?string
    {
        if ($proposal->property_docs_requested_at === null) {
            return 'Os documentos do imóvel ainda não foram pedidos ao cliente.';
        }
        if (($refusal = self::requestRefusal($proposal)) !== null) {
            return $refusal;
        }
        // (A avaliação pedida e as etapas para lá de «Banco Selecionado» já
        // estão no requestRefusal() acima — revisão B do #535.)
        if (self::missingRequired($proposal) === []) {
            return 'Não há documentos do imóvel em falta.';
        }
        if (! filter_var(self::firstHolder($proposal)?->email, FILTER_VALIDATE_EMAIL)) {
            return 'O 1.º titular não tem um email válido.';
        }

        return null;
    }

    /** Dia de calendário (Lisboa) desde o último pedido; 0 = o dia do envio. */
    public static function daysSinceRequest(Proposal $proposal): ?int
    {
        if (! $proposal->property_docs_requested_at) {
            return null;
        }
        $tz = Proposal::DOCS_WINDOW_TIMEZONE;

        return (int) $proposal->property_docs_requested_at->copy()->setTimezone($tz)->startOfDay()
            ->diffInDays(Carbon::now($tz)->startOfDay());
    }

    public const REMINDER_SENT = 'sent';
    public const REMINDER_ALREADY = 'already';
    public const REMINDER_REFUSED = 'refused';
    public const REMINDER_FAILED = 'failed';

    /** Uma chave por processo e por dia, partilhada pelo cron e pelo «Lembrar cliente». */
    public static function reminderDedupeKey(Proposal $proposal): string
    {
        return 'property_docs_reminder:proposal:' . $proposal->id . ':date:' . Carbon::now(Proposal::DOCS_WINDOW_TIMEZONE)->format('Ymd');
    }

    /**
     * O lembrete (email + WhatsApp com consentimento), só com o que falta.
     *
     * No máximo UM por processo e por dia, venha do cron (dia 30) ou da gestora
     * (revisão A do #535: eram duas chaves e o dia 30 podia levar dois). Duas
     * camadas, como no LF-1461: a linha em proposal_email_logs (escrita pelo
     * listener, pode chegar atrasada pela fila) e uma reivindicação atómica na
     * cache, largada se nada sair.
     */
    public static function sendReminder(Proposal $proposal, ?User $by = null): string
    {
        if (self::remindRefusal($proposal) !== null) {
            return self::REMINDER_REFUSED;
        }

        $dedupeKey = self::reminderDedupeKey($proposal);
        $claimKey = 'property_docs_reminder_claim:' . $proposal->id . ':' . Carbon::now(Proposal::DOCS_WINDOW_TIMEZONE)->format('Ymd');
        if (ProposalEmailLog::where('dedupe_key', $dedupeKey)->exists()
            || ! \Illuminate\Support\Facades\Cache::add($claimKey, true, now()->addDay())) {
            return self::REMINDER_ALREADY;
        }

        try {
            $proposal->loadProposalDetails();
            $details = $proposal->proposalDetails;
            $firstHolder = self::firstHolder($proposal);
            $missing = self::missingRequired($proposal);
            $uploadUrl = \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token]);

            $ok = EmailNotificationService::send(
                'funding_property_documents_reminder',
                [
                    'client_name'       => $firstHolder->name,
                    'financing_type'    => $details?->financing_type,
                    'bank_name'         => $proposal->selected_bank_name,
                    'proposal_id'       => $proposal->id,
                    'upload_url'        => $uploadUrl,
                    'missing_documents' => $missing,
                    'is_manual'         => $by !== null,
                    'rgpd_withdraw_url' => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
                    '_dedupe_key'       => $dedupeKey,
                ],
                $proposal,
                $firstHolder->email
            );

            $label = WhatsAppService::processLabel(FinancingType::labelOrGeneric($details?->financing_type), $proposal);
            WhatsAppService::sendToHolder(
                $firstHolder,
                $proposal,
                'funding_property_documents_reminder',
                [$firstHolder->name, $label, $uploadUrl],
                "Olá {$firstHolder->name}, continuam em falta documentos do imóvel no seu processo de {$label} no Grupo L&F. Pode enviá-los aqui: {$uploadUrl} Obrigado.",
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Cache::forget($claimKey);
            throw $e;
        }

        if (! $ok) {
            \Illuminate\Support\Facades\Cache::forget($claimKey);

            return self::REMINDER_FAILED;
        }

        self::history($proposal, $by, ($by
            ? 'Lembrete dos documentos do imóvel enviado ao cliente por ' . $by->name
            : 'Lembrete automático dos documentos do imóvel enviado ao cliente')
            . ' (' . count($missing) . ' em falta).');

        return self::REMINDER_SENT;
    }

    /**
     * «Avaliação pedida em <data>» — o estado dentro de «Banco Selecionado»
     * (Q2: sem etapa nova). Não muda a etapa.
     */
    public static function valuationRefusal(Proposal $proposal): ?string
    {
        if (in_array($proposal->stage, Proposal::CLOSED_STAGES, true)) {
            return 'O processo está fechado (' . $proposal->stage . ').';
        }
        if ($proposal->stage !== 'Banco Selecionado') {
            return 'A avaliação marca-se na etapa «Banco Selecionado».';
        }

        return null;
    }

    public static function markValuationRequested(Proposal $proposal, User $by, bool $requested, ?Carbon $at = null): void
    {
        $proposal->property_valuation_requested_at = $requested ? ($at ?? now()) : null;
        $proposal->property_valuation_requested_by = $requested ? $by->id : null;
        $proposal->save();

        self::history($proposal, $by, $requested
            ? 'Avaliação do imóvel pedida ao banco em ' . $proposal->property_valuation_requested_at->copy()->setTimezone(Proposal::DOCS_WINDOW_TIMEZONE)->format('d-m-Y') . ' (marcado por ' . $by->name . ').'
            : 'Marcação «Avaliação pedida» retirada por ' . $by->name . '.');
    }

    /** Porque é que a equipa não pode arquivar aqui um documento do imóvel; null = pode. */
    public static function staffUploadRefusal(Proposal $proposal): ?string
    {
        if ((int) $proposal->business_sector_id !== 2) {
            return 'Só os processos de crédito têm documentos do imóvel.';
        }
        if (in_array($proposal->stage, Proposal::CLOSED_STAGES, true)) {
            return 'O processo está fechado (' . $proposal->stage . ').';
        }
        if ($proposal->rgpdWithdrawn() || $proposal->documentsBlockedByPendingRgpd()) {
            return 'O RGPD não está aceite por todos os titulares — não se guardam documentos do cliente.';
        }

        return null;
    }

    /**
     * Revisão B do #535: a gestora arquiva um documento do imóvel que o cliente
     * lhe mandou por outra via (email, em mão). Conta como recebido — a linha
     * deixa de estar «Em falta» e o cliente deixa de ser lembrado — e, como
     * todo o ficheiro da equipa, o cliente não o pode apagar (created_by).
     */
    public static function staffUpload(UploadedFile $file, Proposal $proposal, FundingRequiredDocument $slot, User $by): Document
    {
        $document = self::storeUpload($file, $proposal, $slot);
        $document->forceFill(['created_by' => $by->id])->save();

        self::history($proposal, $by, "Documento do imóvel «{$slot->title}» carregado por {$by->name}.");

        return $document;
    }

    /**
     * Revisão A do #535: um documento do imóvel que seguiu para um banco (envio
     * imediato ou agendado) fica fechado para o cliente — o mesmo critério dos
     * documentos da análise já aprovados (review_status 'approved'): apagá-lo
     * tirava ao processo o papel que o banco recebeu.
     */
    public static function lockSentToBank(Proposal $proposal, array $documentIds): void
    {
        if ($documentIds === []) {
            return;
        }

        Document::where('proposal_id', $proposal->id)
            ->whereIn('id', $documentIds)
            ->whereIn('funding_required_document_id', FundingRequiredDocument::query()->propertySlots()->select('id'))
            ->update(['review_status' => 'approved']);
    }

    /** Porque é que o cliente não pode apagar este ficheiro do imóvel; null = pode. */
    public static function clientDeleteRefusal(Document $document): ?string
    {
        if ($document->created_by !== null) {
            return __('Este ficheiro foi adicionado pela tua gestora e não pode ser removido aqui. Se não estiver certo, fala com ela.');
        }
        if ($document->review_status === 'approved') {
            return __('Este ficheiro já seguiu para o banco e não pode ser removido. Se houver um engano, fala com a tua gestora.');
        }

        return null;
    }

    private static function firstHolder(Proposal $proposal)
    {
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (! $details || ! method_exists($details, 'accountHolders')) {
            return null;
        }

        return $details->accountHolders()->where('first_holder', true)->first()
            ?? $details->accountHolders()->first();
    }

    private static function history(Proposal $proposal, ?User $by, string $description): void
    {
        try {
            ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $by?->id ?? $proposal->creator_id,
                'description'        => $description,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Falha ao registar o histórico do pedido do imóvel', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }
    }
}
