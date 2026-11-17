<?php

namespace App\Services;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-1101 — «Outros documentos»: pedidos de documentos OPCIONAIS que a gestora
 * acrescenta a um processo, com o título que ela escreve (ex.: «CV», «Relatório
 * de contas»).
 *
 * Cada pedido é uma linha de funding_required_documents do âmbito do processo
 * (kind = 'extra', proposal_id, financing_type = EXTRA_LIST_TYPE, sempre
 * opcional e partilhada). O '#processo' nunca é igual a um tipo real, por isso
 * nenhuma leitura da lista do tipo (forType(), FundingDocumentsMode::rows) a
 * vê: só as leituras que juntam os pedidos do processo de propósito
 * (FundingDocumentsMode::rowsForProposal) — a página do cliente, o upload, o
 * painel da gestora e o ciclo de validação. Os lembretes e a submissão contam só
 * as linhas obrigatórias, por isso um pedido destes nunca bloqueia a submissão
 * nem gera lembretes.
 *
 * O email ao cliente (funding_additional_docs_request, Definições de Email) é
 * UM por gravação: a gestora escreve um ou vários títulos e carrega em
 * «Guardar e avisar o cliente» — um email com a lista toda.
 */
final class FundingExtraDocumentRequestService
{
    public const EMAIL_KEY = 'funding_additional_docs_request';

    /** Título livre, mas curto: é uma linha na página e no email. */
    public const TITLE_MAX = 120;

    /** Um processo não precisa de mais do que isto; trava enganos de cópia. */
    public const MAX_PER_PROCESS = 10;

    /** @return Collection<int, FundingRequiredDocument> */
    public static function requests(Proposal $proposal): Collection
    {
        return FundingRequiredDocument::query()->extrasFor($proposal->id)->get();
    }

    /**
     * Porque é que a gestora não pode (agora) criar, renomear ou remover
     * pedidos; null = pode.
     *
     * Só enquanto a fase documental está aberta: a página do cliente só aceita
     * ficheiros da análise até à aprovação e antes de a etapa passar da fase
     * documental (#514, LF-1460). Um pedido criado depois disso aparecia ao
     * cliente sem ele o poder carregar. (Pergunta em aberto no card.)
     */
    public static function manageRefusal(Proposal $proposal): ?string
    {
        if ((int) $proposal->business_sector_id !== 2) {
            return 'Só os processos de crédito têm pedido de documentos.';
        }
        if (in_array($proposal->stage, Proposal::COMPLETED_STAGES, true)) {
            return 'O processo está fechado (' . $proposal->stage . '): não se pede nada ao cliente.';
        }
        if ($proposal->rgpdWithdrawn()) {
            return 'O consentimento RGPD foi retirado: não se pede nada ao cliente.';
        }
        if ($proposal->docs_approved_at !== null || $proposal->analysisDocsClosedByStage()) {
            return 'A fase documental já terminou: o cliente já não pode carregar documentos na página.';
        }

        return null;
    }

    /** Porque é que este pedido não pode ser removido; null = pode. */
    public static function removeRefusal(FundingRequiredDocument $request): ?string
    {
        if (Document::where('funding_required_document_id', $request->id)->exists()) {
            return 'Este pedido já tem ficheiros carregados: não pode ser removido. Muda-lhe o título, se for preciso.';
        }

        return null;
    }

    public static function cleanTitle(?string $title): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $title));
    }

    /**
     * Cria os pedidos e, se $notify, avisa o cliente com um só email.
     *
     * @param  list<string>  $titles  já validados (não vazios, <= TITLE_MAX)
     * @return array{created: Collection, emailed: bool|null} emailed null = não se tentou
     */
    public static function create(Proposal $proposal, array $titles, User $by, bool $notify): array
    {
        $created = DB::transaction(function () use ($proposal, $titles, $by) {
            $order = (int) FundingRequiredDocument::query()->extrasFor($proposal->id)->max('order');
            $rows = collect();
            foreach ($titles as $title) {
                $rows->push(FundingRequiredDocument::create([
                    'financing_type' => FundingRequiredDocument::EXTRA_LIST_TYPE,
                    'kind'           => FundingRequiredDocument::KIND_EXTRA,
                    'proposal_id'    => $proposal->id,
                    'created_by'     => $by->id,
                    'title'          => $title,
                    'subtitle'       => null,
                    'order'          => ++$order,
                    'is_required'    => false,
                    'is_per_holder'  => false,
                ]));
            }

            return $rows;
        });

        self::history($proposal, $by, 'Pedido de documentos adicionais (opcionais) criado por ' . $by->name . ': '
            . $created->map(fn ($r) => '«' . $r->title . '»')->implode(', ') . '.');

        $emailed = $notify ? self::notifyClient($proposal, $created, $by) : null;

        return ['created' => $created, 'emailed' => $emailed];
    }

    public static function rename(Proposal $proposal, FundingRequiredDocument $request, string $title, User $by): void
    {
        $old = $request->title;
        $request->update(['title' => $title]);
        self::history($proposal, $by, "Pedido de documento adicional «{$old}» renomeado para «{$title}» por {$by->name}.");
    }

    public static function remove(Proposal $proposal, FundingRequiredDocument $request, User $by): void
    {
        $title = $request->title;
        $request->delete();
        self::history($proposal, $by, "Pedido de documento adicional «{$title}» removido por {$by->name}.");
    }

    /**
     * O email ao 1.º titular, com o link da página de documentos que ele já
     * tem. Só quando esse link já saiu (antes disso os pedidos seguem com o
     * pedido de documentos) e com o RGPD aceite por todos.
     *
     * @return bool|null true enviado; false falhou ou está desligado; null não se aplica
     */
    public static function notifyClient(Proposal $proposal, Collection $requests, ?User $by = null): ?bool
    {
        if (empty($proposal->docs_request_token) || $proposal->docs_request_sent_at === null) {
            return null;
        }
        if (! $proposal->rgpdFullyAccepted()) {
            return null;
        }

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $firstHolder = $details?->accountHolders()->where('first_holder', true)->first()
            ?? $details?->accountHolders()->first();
        if (! $firstHolder || ! filter_var($firstHolder->email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $sent = EmailNotificationService::send(
            self::EMAIL_KEY,
            [
                'client_name'       => $firstHolder->name,
                'financing_type'    => $details?->financing_type,
                'proposal_id'       => $proposal->id,
                'upload_url'        => \App\Support\AppUrl::route('public.docs.show', ['token' => $proposal->docs_request_token]),
                'documents'         => $requests->map(fn ($r) => ['title' => $r->title])->values()->all(),
                'rgpd_withdraw_url' => ProposalRgpdConsent::withdrawUrlForProposal($proposal),
            ],
            $proposal,
            $firstHolder->email
        );

        if ($sent) {
            self::history($proposal, $by, 'Cliente avisado por email dos documentos adicionais pedidos.');
        } else {
            Log::warning('LF-1101: email dos documentos adicionais não enviado', ['proposal_id' => $proposal->id]);
        }

        return $sent;
    }

    /** O que o painel da gestora precisa. */
    public static function panelPayload(Proposal $proposal, bool $canManage): array
    {
        $requests = self::requests($proposal);
        $fileCounts = Document::whereIn('funding_required_document_id', $requests->pluck('id'))
            ->whereNull('purged_at')
            ->selectRaw('funding_required_document_id, count(*) as c')
            ->groupBy('funding_required_document_id')
            ->pluck('c', 'funding_required_document_id');
        $creators = User::whereIn('id', $requests->pluck('created_by')->filter()->unique())->pluck('name', 'id');
        $refusal = self::manageRefusal($proposal);

        return [
            'items' => $requests->map(fn ($r) => [
                'id'                    => $r->id,
                'title'                 => $r->title,
                'files_count'           => (int) ($fileCounts[$r->id] ?? 0),
                'created_by_name'       => $creators[$r->created_by] ?? null,
                'created_at_formatted'  => $r->created_at?->format('d-m-Y H:i'),
            ])->values()->all(),
            'can_manage'   => $canManage && $refusal === null,
            'refusal'      => $canManage ? $refusal : null,
            // O email só sai com o link já enviado; a gestora vê-o antes de gravar.
            'can_notify'   => ! empty($proposal->docs_request_token) && $proposal->docs_request_sent_at !== null,
            'title_max'    => self::TITLE_MAX,
            'max'          => self::MAX_PER_PROCESS,
        ];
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
            Log::warning('LF-1101: falha ao registar o histórico', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }
    }
}
