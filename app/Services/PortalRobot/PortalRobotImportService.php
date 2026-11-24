<?php

namespace App\Services\PortalRobot;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\PortalRobotRun;
use App\Models\Proposal;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\FundingDocumentRequestService;
use App\Services\PropertyDocumentRequestService;
use App\Support\FundingDocumentsMode;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * LF-1560 (fase B, fatia 1) — arquiva o resultado do robô dos portais.
 *
 * O robô (tools/portal-robot) corre num Chrome onde uma PESSOA já fez o login
 * no portal e deixa numa pasta um `manifest.json` e os PDFs. Aqui cada PDF
 * entra nos documentos do titular, no espaço do pedido de documentos
 * (`funding_required_documents`) com o título que o card fixou, como se o
 * cliente o tivesse carregado na página por token: o mesmo armazenamento
 * (cifrado, disco privado), as mesmas guardas (processo fechado, documentação
 * aprovada, fase documental terminada, RGPD por assinar, consentimento
 * retirado) e o mesmo ciclo (fica «por submeter» até o cliente carregar em
 * «Submeter documentos»; a gestora revê e aprova como hoje). A diferença é a
 * origem: `documents.origin = 'portal'` («obtido automaticamente do portal»).
 *
 * O que falhou fica marcado no registo de auditoria (`portal_robot_runs`) e
 * no aviso à gestora. Nada aqui vê ou guarda dados de login.
 *
 * Com PORTAL_ROBOT_ENABLED desligada não se escreve nada.
 */
final class PortalRobotImportService
{
    public const ORIGIN = 'portal';

    public const ORIGIN_LABEL = 'Obtido automaticamente do portal';

    public const MANIFEST = 'manifest.json';

    public const MANIFEST_SCHEMA = 'lf1560-portal-robot/1';

    /** Documento do robô → título do espaço no pedido de documentos (tabela do card LF-1560). */
    public const SLOT_TITLES = [
        'at_irs'              => 'Declaração de IRS + Nota de Liquidação',
        'at_liquidacao'       => 'Declaração de IRS + Nota de Liquidação',
        'at_domicilio'        => 'Certidão de Domicílio Fiscal – AT',
        'at_nao_divida'       => 'Certidão de Não Dívida – AT e Segurança Social',
        'ss_nao_divida'       => 'Certidão de Não Dívida – AT e Segurança Social',
        'at_predial_negativa' => 'Certidão Predial Negativa – AT',
        'at_caderneta'        => 'Caderneta Predial',
        // fase 2 (só com Chave Móvel Digital): o robô ainda não o obtém.
        'bdp_mapa'            => 'Mapa de Responsabilidades do Banco de Portugal',
    ];

    /** Nome do ficheiro arquivado e linha do aviso. */
    public const DOC_LABELS = [
        'at_irs'              => 'Comprovativo de entrega do IRS',
        'at_liquidacao'       => 'Nota de liquidação do IRS',
        'at_domicilio'        => 'Certidão de domicílio fiscal',
        'at_nao_divida'       => 'Certidão de não dívida (AT)',
        'ss_nao_divida'       => 'Declaração de não dívida (Segurança Social)',
        'at_predial_negativa' => 'Certidão predial negativa',
        'at_caderneta'        => 'Caderneta predial',
        'bdp_mapa'            => 'Mapa de responsabilidades (Banco de Portugal)',
    ];

    /** Porque é que um documento não foi arquivado, para o aviso à gestora. */
    public const OUTCOME_LABELS = [
        'login_required'    => 'a sessão no portal terminou',
        'not_available'     => 'não está disponível no portal',
        'unexpected_screen' => 'o portal mostrou um ecrã inesperado',
        'error'             => 'erro ao obter do portal',
        'not_requested'     => 'não faz parte do pedido deste processo',
        'invalid_file'      => 'o ficheiro recebido não é um PDF válido',
        'refused'           => 'o processo já não aceita documentos',
        'property_not_requested' => 'os documentos do imóvel ainda não foram pedidos',
        'duplicate'         => 'já tinha sido arquivado',
        'unknown_document'  => 'documento desconhecido',
        'identity_mismatch' => 'a conta do portal não corresponde ao titular',
        'identity_unknown'  => 'não foi possível confirmar que a conta do portal é do titular',
    ];

    private const ROBOT_STATUSES = ['ok', 'login_required', 'not_available', 'unexpected_screen', 'error', 'identity_mismatch', 'identity_unknown'];

    /** O NIF de um titular com 9 dígitos, ou null. */
    public static function normaliseNif(?string $nif): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $nif);

        return preg_match('/^\d{9}$/', $digits) ? $digits : null;
    }

    /**
     * MED-2 (revisão do #805): a conta com que se entrou no portal é a do
     * titular? O robô lê o NIF da sessão do portal e deixa no manifest só
     * sha256("<sal>:<NIF>") por portal; aqui compara-se com o NIF do titular.
     * Um portal sem hash, um titular sem NIF ou um hash diferente: nada desse
     * resultado é arquivado. O NIF lido no portal nunca chega aqui.
     *
     * @param  array{salt: ?string, at: ?string, ss: ?string}  $identity
     * @param  list<string>  $portals  os portais com documentos «ok»
     * @return ?string null (confere) | identity_mismatch | identity_unknown
     */
    public static function identityVerdict(AccountHolder $holder, array $identity, array $portals): ?string
    {
        $nif = self::normaliseNif($holder->nif);
        $verdict = null;
        foreach ($portals as $portal) {
            $hash = $identity[$portal] ?? null;
            if ($nif === null || $identity['salt'] === null || $hash === null) {
                $verdict ??= 'identity_unknown';
                continue;
            }
            if (! hash_equals(hash('sha256', $identity['salt'] . ':' . $nif), $hash)) {
                return 'identity_mismatch';
            }
        }

        return $verdict;
    }

    private const MAX_BYTES = 16 * 1024 * 1024; // o mesmo limite do upload do cliente

    public static function enabled(): bool
    {
        return (bool) config('portal_robot.enabled');
    }

    /**
     * Arquiva o resultado de uma corrida do robô.
     *
     * @return PortalRobotRun|null null com a flag desligada (nada foi escrito)
     *
     * @throws \InvalidArgumentException titular de outro processo, manifest inválido
     * @throws PortalRobotRefused       processo com o consentimento retirado (nada é escrito)
     */
    public static function import(Proposal $proposal, AccountHolder $holder, string $dir, ?User $by = null, string $source = 'artisan', bool $autoSubmit = false): ?PortalRobotRun
    {
        if (! self::enabled()) {
            return null;
        }

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (! $details || ! $details->accountHolders()->whereKey($holder->id)->exists()) {
            throw new \InvalidArgumentException('O titular não pertence a este processo.');
        }

        [$root, $entries, $identity] = self::readManifest($dir);
        $financingType = (string) ($details->financing_type ?? '');
        $okPortals = array_values(array_unique(array_map(
            fn ($e) => str_starts_with($e['doc'], 'ss_') ? 'ss' : 'at',
            array_filter($entries, fn ($e) => $e['status'] === 'ok')
        )));
        // a conta do portal não é (ou não se sabe se é) a do titular: NADA é arquivado
        $identityRefusal = $okPortals === [] ? null : self::identityVerdict($holder, $identity, $okPortals);

        $run = DB::transaction(function () use ($proposal, $holder, $root, $entries, $financingType, $by, $source, $autoSubmit, $identityRefusal) {
            $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->first();
            // Um processo expurgado não ganha documentos nem linhas novas.
            if (! $locked || $locked->rgpdWithdrawn()) {
                throw new PortalRobotRefused('rgpd_withdrawn');
            }

            $analysisRefusal = self::analysisRefusal($locked);
            // Not asked for yet is not the same as closed: the notice says which.
            $propertyRefusal = match (true) {
                $locked->property_docs_requested_at === null => 'property_not_requested',
                PropertyDocumentRequestService::pageRefusal($locked) !== null => 'property_closed',
                default => null,
            };
            $analysisSlots = FundingDocumentsMode::rowsQuery($financingType)->get();
            $propertySlots = FundingRequiredDocument::query()->propertySlots()->get();
            $seen = self::alreadyFiled($locked, $holder);

            $rows = [];
            $refusals = [];
            foreach ($entries as $entry) {
                $row = [
                    'doc'          => $entry['doc'],
                    'part'         => $entry['part'],
                    'robot_status' => $entry['status'],
                    'outcome'      => null,
                    'slot_id'      => null,
                    'document_id'  => null,
                    'sha256'       => null,
                ];
                $title = self::SLOT_TITLES[$entry['doc']] ?? null;
                if ($title === null) {
                    $rows[] = array_replace($row, ['outcome' => 'unknown_document']);
                    continue;
                }
                if ($entry['status'] !== 'ok') {
                    $rows[] = array_replace($row, ['outcome' => $entry['status']]);
                    continue;
                }
                if ($identityRefusal !== null) {
                    $rows[] = array_replace($row, ['outcome' => $identityRefusal]);
                    continue;
                }

                $slot = $analysisSlots->first(fn (FundingRequiredDocument $s) => trim($s->title) === $title)
                    ?? $propertySlots->first(fn (FundingRequiredDocument $s) => trim($s->title) === $title);
                if (! $slot) {
                    $rows[] = array_replace($row, ['outcome' => 'not_requested']);
                    continue;
                }
                $row['slot_id'] = $slot->id;

                $refusal = $slot->isPropertySlot() ? $propertyRefusal : $analysisRefusal;
                if ($refusal !== null) {
                    $refusals[] = $refusal;
                    $rows[] = array_replace($row, ['outcome' => $refusal === 'property_not_requested' ? 'property_not_requested' : 'refused']);
                    continue;
                }

                $path = $root . DIRECTORY_SEPARATOR . $entry['file'];
                $bytes = self::readPdf($path);
                if ($bytes === null) {
                    $rows[] = array_replace($row, ['outcome' => 'invalid_file']);
                    continue;
                }
                $sha = hash('sha256', $bytes);
                $row['sha256'] = $sha;
                if ($entry['sha256'] !== null && ! hash_equals($entry['sha256'], $sha)) {
                    $rows[] = array_replace($row, ['outcome' => 'invalid_file']);
                    continue;
                }
                if (isset($seen[$slot->id . ':' . $sha])) {
                    $rows[] = array_replace($row, ['outcome' => 'duplicate', 'document_id' => $seen[$slot->id . ':' . $sha]]);
                    continue;
                }

                $document = self::store($locked, $holder, $slot, $path, $entry, $autoSubmit);
                $seen[$slot->id . ':' . $sha] = $document->id;
                $rows[] = array_replace($row, ['outcome' => 'filed', 'document_id' => $document->id]);
            }

            $filed = count(array_filter($rows, fn ($r) => in_array($r['outcome'], ['filed', 'duplicate'], true)));
            $status = match (true) {
                $rows !== [] && $filed === count($rows) => 'ok',
                $filed > 0 => 'partial',
                $refusals !== [] => 'refused',
                default => 'failed',
            };

            return PortalRobotRun::create([
                'proposal_id'       => $locked->id,
                'account_holder_id' => $holder->id,
                'requested_by'      => $by?->id,
                'source'            => $source,
                'status'            => $status,
                'refusal'           => $identityRefusal ?? ($refusals[0] ?? null),
                'documents'         => $rows,
                'finished_at'       => now(),
            ]);
        });

        if ($run->status !== 'refused') {
            self::notify($proposal->fresh(), $holder, $run);
        }

        return $run;
    }

    /**
     * As guardas da página do cliente para os documentos da análise
     * (DocumentUploadController::upload), relidas debaixo do bloqueio.
     */
    public static function analysisRefusal(Proposal $proposal): ?string
    {
        return match (true) {
            in_array($proposal->stage, Proposal::COMPLETED_STAGES, true) => 'closed',
            $proposal->analysisDocsClosedByStage() => 'analysis_closed',
            $proposal->docs_approved_at !== null => 'approved',
            $proposal->documentsBlockedByPendingRgpd() => 'rgpd_pending',
            default => null,
        };
    }

    /**
     * @return array{0: string, 1: list<array{doc: string, part: ?int, status: string, file: ?string, sha256: ?string}>, 2: array{salt: ?string, at: ?string, ss: ?string}}
     */
    public static function readManifest(string $dir): array
    {
        $root = realpath($dir);
        if ($root === false || ! is_dir($root)) {
            throw new \InvalidArgumentException('A pasta do robô não existe.');
        }
        $manifestPath = $root . DIRECTORY_SEPARATOR . self::MANIFEST;
        if (! is_file($manifestPath)) {
            throw new \InvalidArgumentException('A pasta do robô não tem manifest.json.');
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest) || ($manifest['schema'] ?? null) !== self::MANIFEST_SCHEMA || ! is_array($manifest['results'] ?? null)) {
            throw new \InvalidArgumentException('manifest.json inválido.');
        }

        $entries = [];
        foreach ($manifest['results'] as $r) {
            if (! is_array($r)) {
                throw new \InvalidArgumentException('manifest.json inválido.');
            }
            $doc = (string) ($r['doc'] ?? '');
            $status = (string) ($r['status'] ?? '');
            if (! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $doc) || ! in_array($status, self::ROBOT_STATUSES, true)) {
                throw new \InvalidArgumentException('manifest.json inválido.');
            }
            $file = isset($r['file']) && $r['file'] !== '' ? (string) $r['file'] : null;
            // só um nome simples dentro da pasta: nada de caminhos
            if ($file !== null && ! preg_match('/^[a-z0-9_]{1,60}\.pdf$/', $file)) {
                throw new \InvalidArgumentException('manifest.json inválido.');
            }
            if ($status === 'ok' && $file === null) {
                throw new \InvalidArgumentException('manifest.json inválido.');
            }
            $sha = isset($r['sha256']) && is_string($r['sha256']) && preg_match('/^[a-f0-9]{64}$/', $r['sha256']) ? $r['sha256'] : null;
            $entries[] = [
                'doc'    => $doc,
                'part'   => isset($r['part']) && is_int($r['part']) ? $r['part'] : null,
                'status' => $status,
                'file'   => $file,
                'sha256' => $sha,
            ];
        }

        $raw = is_array($manifest['identity'] ?? null) ? $manifest['identity'] : [];
        $hex = fn ($v, $len) => is_string($v) && preg_match('/^[a-f0-9]{' . $len . '}$/', $v) ? $v : null;
        $identity = ['salt' => $hex($raw['salt'] ?? null, 32), 'at' => $hex($raw['at'] ?? null, 64), 'ss' => $hex($raw['ss'] ?? null, 64)];

        return [$root, $entries, $identity];
    }

    /** O PDF, ou null se não existir, for grande demais ou não começar por %PDF. */
    private static function readPdf(string $path): ?string
    {
        if (! is_file($path) || is_link($path)) {
            return null;
        }
        $size = filesize($path);
        if ($size === false || $size < 5 || $size > self::MAX_BYTES) {
            return null;
        }
        $bytes = file_get_contents($path);

        return is_string($bytes) && str_starts_with($bytes, '%PDF-') ? $bytes : null;
    }

    /** slot:sha256 → document id, dos imports anteriores deste titular que ainda estão arquivados. */
    private static function alreadyFiled(Proposal $proposal, AccountHolder $holder): array
    {
        $map = [];
        $runs = PortalRobotRun::where('proposal_id', $proposal->id)->where('account_holder_id', $holder->id)->get();
        foreach ($runs as $run) {
            foreach ((array) $run->documents as $row) {
                if (($row['outcome'] ?? null) === 'filed' && ! empty($row['sha256']) && ! empty($row['document_id'])) {
                    $map[$row['slot_id'] . ':' . $row['sha256']] = (int) $row['document_id'];
                }
            }
        }
        if ($map === []) {
            return [];
        }
        $alive = Document::whereIn('id', array_values($map))->whereNull('purged_at')->pluck('id')->all();

        return array_filter($map, fn ($id) => in_array($id, $alive, true));
    }

    private static function store(Proposal $proposal, AccountHolder $holder, FundingRequiredDocument $slot, string $path, array $entry, bool $autoSubmit = false): Document
    {
        $label = self::DOC_LABELS[$entry['doc']] ?? $slot->title;
        $name = $label . ($entry['part'] ? " ({$entry['part']})" : '') . '.pdf';
        $file = new UploadedFile($path, $name, 'application/pdf', null, true);

        $document = $slot->isPropertySlot()
            ? PropertyDocumentRequestService::storeUpload($file, $proposal, $slot)
            : FundingDocumentRequestService::storeUploadedDocument(
                $file,
                $proposal,
                $slot,
                ($slot->is_per_holder || $slot->isCcSlot()) ? $holder->id : null
            );
        // Fatia 2 (André, 30/10): o que o cliente pediu na página e o robô
        // obteve entra JÁ submetido — a gestora vê-o sem esperar pelo
        // «Submeter documentos». Só o ficheiro: nem a etapa nem
        // docs_submitted_at mudam (isso continua a ser o submit do cliente).
        $document->forceFill(array_filter([
            'origin'       => self::ORIGIN,
            'submitted_at' => $autoSubmit && $document->submitted_at === null ? now() : null,
        ]))->save();

        return $document;
    }

    /**
     * O que ainda falta dos portais para o titular, para a linha «Ainda em falta».
     *
     * Um espaço vazio aparece pelo seu título. Um espaço que serve DOIS
     * documentos do robô (IRS + nota de liquidação; não dívida AT + SS) não
     * fica completo com o primeiro (LF-100660): se só tem ficheiros do robô,
     * aparece o documento que falta, pelo nome, como a página o oferece
     * (PortalRobotSessionService::offer). Um ficheiro carregado à mão nesse
     * espaço não diz qual dos dois é, por isso o espaço conta como entregue
     * (e a página deixa de oferecer as duas metades).
     */
    public static function missingPortalSlots(Proposal $proposal, AccountHolder $holder): array
    {
        $proposal->loadProposalDetails();
        $titles = array_values(array_unique(self::SLOT_TITLES));
        $slots = FundingDocumentsMode::rowsQuery((string) ($proposal->proposalDetails?->financing_type ?? ''))->get()
            ->filter(fn (FundingRequiredDocument $s) => in_array(trim($s->title), $titles, true));
        if ($proposal->property_docs_requested_at !== null) {
            $slots = $slots->merge(FundingRequiredDocument::query()->propertySlots()->get()
                ->filter(fn (FundingRequiredDocument $s) => in_array(trim($s->title), $titles, true)));
        }

        $missing = [];
        foreach ($slots as $s) {
            $filled = Document::where('proposal_id', $proposal->id)
                ->where('funding_required_document_id', $s->id)
                ->when($s->is_per_holder, fn ($q) => $q->where('account_holder_id', $holder->id))
                ->whereNull('purged_at')
                ->exists();
            if (! $filled) {
                $missing[] = $s->title;
                continue;
            }
            array_push($missing, ...self::missingSharedHalves($proposal, $s, $s->is_per_holder ? $holder->id : null));
        }

        return array_values(array_unique($missing));
    }

    /** Títulos de espaço que servem dois documentos do robô. */
    public static function sharedSlotTitles(): array
    {
        return array_keys(array_filter(array_count_values(self::SLOT_TITLES), fn ($n) => $n > 1));
    }

    /**
     * Num espaço com ficheiros que serve DOIS documentos do robô, os nomes dos
     * que ainda faltam (LF-100660 aviso à equipa, LF-1816 lembrete ao cliente).
     * Só conta quando o espaço tem só ficheiros do robô: um carregamento à mão
     * não diz qual dos dois é, por isso o espaço conta como entregue. Num espaço
     * que não é por titular ($holderId null), conta o que o robô arquivou para
     * qualquer titular. $submittedOnly: só os ficheiros já submetidos contam
     * (o que a equipa recebeu), como no lembrete.
     */
    public static function missingSharedHalves(Proposal $proposal, FundingRequiredDocument|int $slot, ?int $holderId, bool $submittedOnly = false): array
    {
        $slot = $slot instanceof FundingRequiredDocument ? $slot : FundingRequiredDocument::find($slot);
        $docs = $slot ? array_keys(self::SLOT_TITLES, trim((string) $slot->title), true) : [];
        if (count($docs) < 2) {
            return [];
        }
        $origins = Document::where('proposal_id', $proposal->id)
            ->where('funding_required_document_id', $slot->id)
            ->when($holderId !== null, fn ($q) => $q->where('account_holder_id', $holderId))
            ->when($submittedOnly, fn ($q) => $q->whereNotNull('submitted_at'))
            ->whereNull('purged_at')
            ->pluck('origin');
        if ($origins->isEmpty() || $origins->contains(fn ($o) => $o !== self::ORIGIN)) {
            return [];
        }
        $filedByRobot = PortalRobotSessionService::filedByRobot($proposal);
        $filed = $holderId !== null
            ? ($filedByRobot[$holderId] ?? [])
            : array_merge([], ...array_values($filedByRobot));

        return array_values(array_map(fn ($doc) => self::DOC_LABELS[$doc],
            array_filter($docs, fn ($doc) => ! isset($filed[$doc]))));
    }

    private static function notify(Proposal $proposal, AccountHolder $holder, PortalRobotRun $run): void
    {
        $obtained = [];
        $failed = [];
        foreach ((array) $run->documents as $row) {
            $label = (self::DOC_LABELS[$row['doc']] ?? $row['doc']) . (! empty($row['part']) ? " ({$row['part']})" : '');
            if ($row['outcome'] === 'filed') {
                $obtained[] = $label;
            } elseif ($row['outcome'] !== 'duplicate') {
                $failed[] = $label . ' — ' . (self::OUTCOME_LABELS[$row['outcome']] ?? $row['outcome']);
            }
        }
        // A duplicate was already filed and announced: a run with nothing new
        // and nothing failed has nothing to tell the team.
        if ($obtained === [] && $failed === []) {
            return;
        }

        try {
            EmailNotificationService::send('funding_portal_documents_obtained', [
                'proposal_id'         => $proposal->id,
                'proposal_number'     => $proposal->number,
                'client_name'         => $holder->name,
                'obtained_documents'  => $obtained,
                'failed_documents'    => $failed,
                'missing_documents'   => self::missingPortalSlots($proposal, $holder),
                'obtained_at_formatted' => $run->finished_at?->format('d-m-Y H:i'),
                // fatia 2: pedidos pelo cliente na página, entram já submetidos
                'auto_submitted'      => $run->source === 'session',
                'proposal_detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
            ], $proposal);
        } catch (\Throwable $e) {
            Log::warning('Falha ao avisar a equipa dos documentos obtidos do portal', ['proposal_id' => $proposal->id, 'run_id' => $run->id, 'error' => $e->getMessage()]);
        }
    }
}
