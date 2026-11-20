<?php

namespace App\Services;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
 *
 * LF-1792 — um pedido pode levar um FORMULÁRIO (ex.: o RGPD do próprio banco)
 * que o cliente descarrega, assina e carrega de volta no mesmo pedido. O
 * ficheiro fica cifrado no disco privado, na pasta do processo, e só sai por
 * duas portas: a página do cliente (o token deste processo) e o painel da
 * equipa (quem vê os documentos do processo). O email diz que há formulário e
 * manda para a página; nunca leva o ficheiro.
 */
final class FundingExtraDocumentRequestService
{
    public const EMAIL_KEY = 'funding_additional_docs_request';

    /** Título livre, mas curto: é uma linha na página e no email. */
    public const TITLE_MAX = 120;

    /** Um processo não precisa de mais do que isto; trava enganos de cópia. */
    public const MAX_PER_PROCESS = 10;

    /** LF-1792 — o que o formulário pode ser: PDF, Word (.docx) ou imagem. */
    public const TEMPLATE_EXTENSIONS = ['pdf', 'docx', 'jpg', 'jpeg', 'png'];

    /** LF-1792 — o mesmo limite dos ficheiros que o cliente carrega na página. */
    public const TEMPLATE_MAX_KB = \App\Http\Controllers\DocumentUploadController::UPLOAD_MAX_KB;

    public const TEMPLATE_INVALID_MESSAGE = 'O formulário tem de ser um PDF, um documento Word (.docx) ou uma imagem (JPG/PNG).';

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
    public static function create(Proposal $proposal, array $titles, User $by, bool $notify, array $templates = []): array
    {
        // LF-1792: $templates = o formulário de cada título, pela posição em
        // $titles ([i => ['file' => UploadedFile, 'extension' => …]], já
        // verificado por templateExtension()). Os ficheiros escrevem-se dentro
        // da transação (o caminho leva o id do pedido); se ela não chegar ao
        // fim, os que já foram escritos saem.
        $stored = [];
        try {
            $created = DB::transaction(function () use ($proposal, $titles, $by, $templates, &$stored) {
                $order = (int) FundingRequiredDocument::query()->extrasFor($proposal->id)->max('order');
                $rows = collect();
                foreach (array_values($titles) as $i => $title) {
                    $row = FundingRequiredDocument::create([
                        'financing_type' => FundingRequiredDocument::EXTRA_LIST_TYPE,
                        'kind'           => FundingRequiredDocument::KIND_EXTRA,
                        'proposal_id'    => $proposal->id,
                        'created_by'     => $by->id,
                        'title'          => $title,
                        'subtitle'       => null,
                        'order'          => ++$order,
                        'is_required'    => false,
                        'is_per_holder'  => false,
                    ]);
                    if (isset($templates[$i])) {
                        $path = self::storeTemplateFile($proposal, $row, $templates[$i]['file'], $templates[$i]['extension']);
                        $stored[] = $path;
                        $row->update([
                            'template_path' => $path,
                            'template_name' => self::templateDisplayName($templates[$i]['file'], $templates[$i]['extension']),
                        ]);
                    }
                    $rows->push($row);
                }

                return $rows;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                self::deleteTemplateFile($path, null);
            }
            throw $e;
        }

        self::history($proposal, $by, 'Pedido de documentos adicionais (opcionais) criado por ' . $by->name . ': '
            . $created->map(fn ($r) => '«' . $r->title . '»' . ($r->template_path ? ' (com formulário)' : ''))->implode(', ') . '.');

        $emailed = $notify ? self::notifyClient($proposal, $created, $by) : null;

        return ['created' => $created, 'emailed' => $emailed];
    }

    public static function rename(Proposal $proposal, FundingRequiredDocument $request, string $title, User $by): void
    {
        $old = $request->title;
        $request->update(['title' => $title]);
        self::history($proposal, $by, "Pedido de documento adicional «{$old}» renomeado para «{$title}» por {$by->name}.");
    }

    /**
     * Apaga a linha. LF-1792: o formulário sai do disco DEPOIS do commit
     * (deleteTemplateAfterCommit), para um rollback nunca deixar a linha a
     * apontar para um ficheiro já apagado.
     */
    public static function remove(Proposal $proposal, FundingRequiredDocument $request, User $by): void
    {
        $title = $request->title;
        $templatePath = $request->template_path;
        $requestId = (int) $request->id;
        $request->delete();
        self::history($proposal, $by, "Pedido de documento adicional «{$title}» removido por {$by->name}.");
        self::deleteTemplateAfterCommit($templatePath, $requestId);
    }

    // ——— LF-1792: o formulário do pedido ———

    /**
     * A extensão com que o formulário fica guardado, ou null se não for aceite.
     *
     * O CONTEÚDO tem de bater com a extensão (a regra do currículo do
     * recrutamento, RecrutamentoController::isAcceptedCv): a extensão decide
     * como o ficheiro é servido, e um .docx que o libmagic só vê como zip só é
     * aceite quando lá dentro está mesmo um documento Word.
     */
    public static function templateExtension(mixed $file): ?string
    {
        if (! $file instanceof UploadedFile || ! $file->isValid() || $file->getRealPath() === false) {
            return null;
        }

        $extension = strtolower($file->getClientOriginalExtension());
        // Dos bytes (finfo), não do nome: o nome é do cliente.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath());

        $ok = match ($extension) {
            'pdf'         => $mime === 'application/pdf',
            'jpg', 'jpeg' => $mime === 'image/jpeg',
            'png'         => $mime === 'image/png',
            'docx'        => $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                || ($mime === 'application/zip' && self::zipIsWordDocument($file->getRealPath())),
            default       => false,
        };

        return $ok ? ($extension === 'jpeg' ? 'jpg' : $extension) : null;
    }

    private static function zipIsWordDocument(string $path): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return false;
        }
        $isWord = $zip->locateName('word/document.xml') !== false;
        $zip->close();

        return $isWord;
    }

    /** O nome com que o ficheiro é descarregado: o original, curto, sem separadores de pasta. */
    private static function templateDisplayName(UploadedFile $file, string $extension): string
    {
        $base = trim(str_replace(['/', '\\', "\0"], '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)));
        $base = mb_substr($base !== '' ? $base : 'formulario', 0, 180);

        return $base . '.' . $extension;
    }

    /** Cifrado, no disco privado, na pasta do processo (que «Eliminar processo» apaga inteira). */
    private static function storeTemplateFile(Proposal $proposal, FundingRequiredDocument $request, UploadedFile $file, string $extension): string
    {
        return DocumentStorageService::storeEncryptedPersonalFile(
            $file,
            "proposals/{$proposal->id}/extra_templates/req_{$request->id}",
            $extension
        );
    }

    /**
     * Anexa (ou substitui) o formulário de um pedido, dentro da transação do
     * chamador. O ficheiro anterior sai depois do commit; se a escrita da linha
     * falhar, o novo sai já.
     */
    public static function attachTemplate(Proposal $proposal, FundingRequiredDocument $request, UploadedFile $file, string $extension, User $by): void
    {
        $old = $request->template_path;
        $path = self::storeTemplateFile($proposal, $request, $file, $extension);
        try {
            $request->update([
                'template_path' => $path,
                'template_name' => self::templateDisplayName($file, $extension),
            ]);
        } catch (\Throwable $e) {
            self::deleteTemplateFile($path, (int) $request->id);
            throw $e;
        }
        self::history($proposal, $by, ($old ? 'Formulário substituído' : 'Formulário anexado')
            . " no pedido de documento adicional «{$request->title}» por {$by->name}.");
        self::deleteTemplateAfterCommit($old, (int) $request->id);
    }

    /** Tira o formulário de um pedido; o ficheiro sai depois do commit. */
    public static function detachTemplate(Proposal $proposal, FundingRequiredDocument $request, User $by): void
    {
        $old = $request->template_path;
        if ($old === null) {
            return;
        }
        $request->update(['template_path' => null, 'template_name' => null]);
        self::history($proposal, $by, "Formulário retirado do pedido de documento adicional «{$request->title}» por {$by->name}.");
        self::deleteTemplateAfterCommit($old, (int) $request->id);
    }

    /**
     * Apaga o ficheiro do formulário depois do commit da transação em curso
     * (já, se não houver nenhuma) — o mesmo desenho do FundingDocumentRequestService
     * (as linhas mudam na transação, os ficheiros saem depois).
     */
    private static function deleteTemplateAfterCommit(?string $path, int $requestId): void
    {
        if ($path === null) {
            return;
        }
        DB::afterCommit(fn () => self::deleteTemplateFile($path, $requestId));
    }

    /**
     * Os discos não lançam: um delete recusado é um false. Fica no log com o
     * caminho para se limpar à mão; a pasta do processo ainda o apanha quando o
     * processo for eliminado.
     */
    public static function deleteTemplateFile(?string $path, ?int $requestId): bool
    {
        if ($path === null) {
            return true;
        }
        $deleted = DocumentStorageService::deleteFile($path);
        if (! $deleted) {
            Log::error('LF-1792: o formulário do pedido NÃO saiu do disco', ['request_id' => $requestId, 'path' => $path]);
        }

        return $deleted;
    }

    /**
     * Serve o formulário para descarregar. Quem chama já autorizou (o token do
     * processo, ou a equipa que vê os documentos dele) e já confirmou que o
     * pedido é desse processo. Sempre «attachment», com nosniff e sandbox:
     * nunca corre como página da nossa origem.
     */
    public static function templateDownload(FundingRequiredDocument $request): StreamedResponse
    {
        if (! $request->isExtraSlot() || $request->template_path === null) {
            abort(404);
        }

        try {
            $file = DocumentStorageService::getFileStreamForPath($request->template_path, true);
        } catch (\Throwable $e) {
            Log::error('LF-1792: formulário do pedido ilegível', ['request_id' => $request->id, 'error' => $e->getMessage()]);
            abort(404);
        }

        $name = $request->template_name ?: ('formulario.' . pathinfo($request->template_path, PATHINFO_EXTENSION));
        $fallback = str_replace(['/', '\\', '%', '"'], '_', Str::ascii($name));

        return response()->stream(function () use ($file) {
            echo $file['contents'];
        }, 200, [
            'Content-Type'            => $file['mime_type'],
            'Content-Length'          => strlen($file['contents']),
            'Content-Disposition'     => HeaderUtils::makeDisposition('attachment', $name, $fallback !== '' ? $fallback : 'formulario'),
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control'           => 'private, no-cache, no-store, must-revalidate',
        ]);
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
                'documents'         => $requests->map(fn ($r) => [
                    'title'        => $r->title,
                    // LF-1792: o email diz que há formulário; o ficheiro fica na página.
                    'has_template' => $r->template_path !== null,
                ])->values()->all(),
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
                // LF-1792 — o formulário anexado, pela porta da equipa.
                'template_name'         => $r->template_path ? $r->template_name : null,
                'template_url'          => $r->template_path
                    ? route('process.docs.extra-requests.template.show', ['proposalId' => $proposal->id, 'requestId' => $r->id])
                    : null,
            ])->values()->all(),
            'can_manage'   => $canManage && $refusal === null,
            'refusal'      => $canManage ? $refusal : null,
            // O email só sai com o link já enviado; a gestora vê-o antes de gravar.
            'can_notify'   => ! empty($proposal->docs_request_token) && $proposal->docs_request_sent_at !== null,
            'title_max'    => self::TITLE_MAX,
            'max'          => self::MAX_PER_PROCESS,
            'template_max_mb' => intdiv(self::TEMPLATE_MAX_KB, 1024),
            'template_accept' => implode(',', array_map(fn ($e) => '.' . $e, self::TEMPLATE_EXTENSIONS)),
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
