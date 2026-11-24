<?php

namespace App\Services\PortalRobot;

use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\PortalRobotRun;
use App\Models\PortalRobotSession;
use App\Models\Proposal;
use App\Services\EmailNotificationService;
use App\Services\PropertyDocumentRequestService;
use App\Support\FundingDocumentsMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-1560 (fatia 2) — «Obter automaticamente» na página do pedido de
 * documentos (decisão do André, 30/10).
 *
 *  1. O cliente escolhe, por documento das Finanças / Segurança Social, obter
 *     automaticamente ou carregar à mão.
 *  2. «Obter automaticamente» cria aqui uma sessão e pede ao serviço de
 *     sessões (tools/portal-robot/serve.mjs) um browser isolado com a página
 *     de login do portal REAL. A página do cliente liga-se ao serviço por
 *     WebSocket com um bilhete de uso único, vê o portal e escreve ela mesma
 *     o login. Os eventos de teclado e rato vão do browser do cliente para o
 *     browser isolado; a plataforma nunca os recebe, e o serviço não os lê
 *     nem os guarda.
 *  3. Depois do login o robô da fatia 1 recolhe os documentos; o serviço
 *     devolve-os aqui (callback assinado) e eles entram nos documentos do
 *     titular JÁ SUBMETIDOS (PortalRobotImportService, autoSubmit), com a
 *     auditoria `portal_robot_runs`.
 *  4. Cliente e gestora são avisados, documento a documento (obtido / não
 *     obtido), pelas Definições de Email. O que falhou fica para upload
 *     manual na mesma página.
 *
 * LF-1628 (L&F meeting 05/11): the robot's entry and exit go to the process
 * history (PortalRobotHistory), and the client email waits for the service's
 * `closed` callback — sent once the session browser is destroyed — so it can
 * confirm the access was closed. One email per session, on every outcome
 * (done, partial, cancelled, expired, refused); none when no access was ever
 * opened (busy, service down, failed to start: history only, André Q2 a). A
 * session the service never reports back on is closed by `portal-robot:sweep`.
 *
 * Sem a flag e sem a configuração do serviço nada disto aparece.
 */
final class PortalRobotSessionService
{
    public const PORTALS = ['at', 'ss'];

    public const PORTAL_LABELS = [
        'at' => 'Portal das Finanças',
        'ss' => 'Segurança Social Direta',
    ];

    /** MED-1/LOW-7: o cabeçalho com o segredo do separador que abriu a sessão. */
    public const TAB_HEADER = 'X-Portal-Tab';

    /** LOW-7: a versão do texto de consentimento mostrado (guardada na sessão). Mudar o texto = mudar a versão. */
    public const CONSENT_VERSION = 'lf1560-portal-2026-10-30';

    public const CONSENT_TEXT = 'Autorizo a obtenção destes documentos no :portal em meu nome. Vou entrar eu no portal real, mostrado aqui a partir de um browser seguro: a minha palavra-passe e os códigos de confirmação não são vistos nem guardados. Alguns documentos (como a certidão de não dívida) são emitidos no momento. No fim, a sessão no portal é terminada.';

    /** Os documentos que o robô sabe obter (o mapa da fase A; o BdP é fase 2). */
    public const ROBOT_DOCS = ['at_irs', 'at_liquidacao', 'at_domicilio', 'at_nao_divida', 'at_predial_negativa', 'at_caderneta', 'ss_nao_divida'];

    /** Porque é que uma sessão acabou sem documentos, em palavras para o cliente. */
    public const REASON_LABELS = [
        'client_never_connected' => 'A ligação ao portal não chegou a abrir.',
        'login_timeout'          => 'O tempo para entrar no portal terminou (10 minutos).',
        'idle_timeout'           => 'A sessão terminou por inatividade.',
        'client_left'            => 'A página foi fechada antes de entrar no portal.',
        'cancelled_by_client'    => 'Cancelaste a sessão.',
        'cancelled'              => 'A sessão foi cancelada.',
        'collect_timeout'        => 'O portal demorou demasiado a entregar os documentos.',
        'robot_error'            => 'Não foi possível obter os documentos do portal.',
        'service_unavailable'    => 'O serviço de ligação aos portais não está disponível agora.',
        'busy'                   => 'Estão muitas sessões abertas neste momento. Tenta daqui a alguns minutos.',
        'expired'                => 'A sessão expirou.',
        'service_stopping'       => 'O serviço de ligação aos portais foi reiniciado.',
        'start_failed'           => 'Não foi possível abrir o portal.',
    ];

    /** LF-1628: no access was ever opened — history only, no email (André, Q2 a). */
    public const NO_ACCESS = ['busy', 'start_failed', 'service_unavailable', 'client_never_connected'];

    /** LF-1628: how long a finished session waits for the service's `closed` before the sweep closes it. */
    public const CLOSED_GRACE_MINUTES = 5;

    public static function available(): bool
    {
        $c = config('portal_robot.stream');

        return PortalRobotImportService::enabled()
            && ($c['url'] ?? '') !== ''
            && ($c['public_url'] ?? '') !== ''
            && strlen((string) ($c['secret'] ?? '')) >= 32;
    }

    public static function portalOf(string $doc): string
    {
        return str_starts_with($doc, 'ss_') ? 'ss' : 'at';
    }

    /**
     * O que a página oferece: por titular e por portal, os documentos do robô
     * cujo espaço está pedido neste processo, aberto (as guardas do upload) e
     * ainda vazio para esse titular. Vazio quando não há nada a oferecer.
     *
     * @return array<int, array<string, list<string>>> holder id → portal → doc ids
     */
    public static function offer(Proposal $proposal): array
    {
        if (! self::available() || $proposal->rgpdWithdrawn()) {
            return [];
        }
        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        if (! $details) {
            return [];
        }
        $analysisOpen = PortalRobotImportService::analysisRefusal($proposal) === null;
        $propertyOpen = $proposal->property_docs_requested_at !== null && PropertyDocumentRequestService::pageRefusal($proposal) === null;
        $analysisSlots = FundingDocumentsMode::rowsQuery((string) ($details->financing_type ?? ''))->get();
        $propertySlots = $propertyOpen ? FundingRequiredDocument::query()->propertySlots()->get() : collect();

        $filedByRobot = self::filedByRobot($proposal);
        $offer = [];
        foreach ($details->accountHolders()->orderByDesc('first_holder')->orderBy('id')->get() as $holder) {
            // MED-2: sem NIF do titular não há como confirmar de quem é a conta do portal
            if (PortalRobotImportService::normaliseNif($holder->nif) === null) {
                continue;
            }
            foreach (self::ROBOT_DOCS as $doc) {
                $slot = self::slotFor($doc, $analysisSlots, $propertySlots);
                if (! $slot) {
                    continue;
                }
                if (! ($slot->isPropertySlot() ? $propertyOpen : $analysisOpen)) {
                    continue;
                }
                // Um espaço que serve DOIS documentos do robô (IRS + nota de
                // liquidação; não dívida AT + SS) não fica «cheio» com o
                // primeiro: o que conta é se ESTE documento já veio do portal.
                // Um carregamento à mão nesse espaço não diz qual dos dois é:
                // o documento já foi submetido, por isso nenhum dos dois volta
                // a ser oferecido, como no aviso à equipa (LF-100660).
                $shared = count(array_keys(PortalRobotImportService::SLOT_TITLES, $slot->title !== null ? trim($slot->title) : '', true)) > 1;
                if ($shared
                    ? (isset($filedByRobot[$holder->id][$doc]) || self::slotFilled($proposal, $slot, $holder, exceptRobot: true))
                    : self::slotFilled($proposal, $slot, $holder)) {
                    continue;
                }
                $offer[$holder->id][self::portalOf($doc)][] = $doc;
            }
        }

        return $offer;
    }

    private static function slotFor(string $doc, Collection $analysisSlots, Collection $propertySlots): ?FundingRequiredDocument
    {
        $title = PortalRobotImportService::SLOT_TITLES[$doc] ?? null;
        if ($title === null) {
            return null;
        }

        return $analysisSlots->first(fn (FundingRequiredDocument $s) => trim($s->title) === $title)
            ?? $propertySlots->first(fn (FundingRequiredDocument $s) => trim($s->title) === $title);
    }

    /**
     * holder id → doc id → true, para o que o robô arquivou e ainda está nos
     * documentos. Também a linha «Ainda em falta» do aviso à equipa (LF-100660).
     */
    public static function filedByRobot(Proposal $proposal): array
    {
        $rows = [];
        foreach (PortalRobotRun::where('proposal_id', $proposal->id)->get() as $run) {
            foreach ((array) $run->documents as $row) {
                if (in_array($row['outcome'] ?? null, ['filed', 'duplicate'], true) && ! empty($row['document_id'])) {
                    $rows[] = [$run->account_holder_id, $row['doc'], (int) $row['document_id']];
                }
            }
        }
        if ($rows === []) {
            return [];
        }
        $alive = self::aliveDocumentIds(array_column($rows, 2));
        $map = [];
        foreach ($rows as [$holderId, $doc, $documentId]) {
            if (in_array($documentId, $alive, true)) {
                $map[$holderId][$doc] = true;
            }
        }

        return $map;
    }

    /**
     * Of these document ids, the ones still on the process (not deleted, not
     * purged): what «filed by the robot» means for the offer and for the result
     * card alike (LF-100687).
     *
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    private static function aliveDocumentIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        return Document::whereIn('id', $ids)->whereNull('purged_at')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** $exceptRobot: only a file that did not come from the portal robot counts (a hand upload). */
    private static function slotFilled(Proposal $proposal, FundingRequiredDocument $slot, AccountHolder $holder, bool $exceptRobot = false): bool
    {
        return Document::where('proposal_id', $proposal->id)
            ->where('funding_required_document_id', $slot->id)
            ->when($slot->is_per_holder || $slot->isCcSlot(), fn ($q) => $q->where('account_holder_id', $holder->id))
            ->when($exceptRobot, fn ($q) => $q->where(fn ($w) => $w->whereNull('origin')->orWhere('origin', '!=', PortalRobotImportService::ORIGIN)))
            ->whereNull('purged_at')
            ->exists();
    }

    /** Uma sessão ativa que já passou o tecto da plataforma fica expirada (lida, ou pelo portal-robot:sweep). */
    public static function refresh(PortalRobotSession $session): PortalRobotSession
    {
        if ($session->isActive() && $session->expires_at->isPast()) {
            $session->forceFill(self::expiry($session))->save();
        }

        return $session;
    }

    /**
     * LF-1628: it ended when the ceiling passed, not when someone noticed; and
     * a page that never connected (still starting/waiting) had no access
     * opened at all, so no email (André, Q2 a).
     */
    private static function expiry(PortalRobotSession $session): array
    {
        return [
            'status'      => 'expired',
            'reason'      => in_array($session->status, ['starting', 'waiting'], true) ? 'client_never_connected' : 'expired',
            'finished_at' => $session->expires_at,
        ];
    }

    /**
     * Abre uma sessão. Devolve [sessão, null, segredo do separador] ou
     * [null, mensagem para o cliente, null]. O segredo só sai nesta resposta:
     * a página guarda-o em memória e apresenta-o para ver o estado, pedir
     * bilhetes e cancelar (aqui fica só o sha256).
     *
     * @param  list<string>  $docs
     * @return array{0: ?PortalRobotSession, 1: ?string, 2: ?string}
     */
    public static function start(Proposal $proposal, AccountHolder $holder, string $portal, array $docs, string $consentVersion = self::CONSENT_VERSION): array
    {
        $nif = PortalRobotImportService::normaliseNif($holder->nif);
        if ($nif === null) {
            return [null, 'Para obter os documentos automaticamente precisamos do NIF do titular. Podes carregá-los à mão.', null];
        }
        $offered = self::offer($proposal)[$holder->id][$portal] ?? [];
        $docs = array_values(array_unique($docs));
        if ($docs === [] || array_diff($docs, $offered) !== []) {
            return [null, 'Estes documentos já não podem ser obtidos automaticamente. Podes carregá-los à mão.', null];
        }

        $tabKey = bin2hex(random_bytes(32));
        $session = DB::transaction(function () use ($proposal, $holder, $portal, $docs, $tabKey, $consentVersion) {
            Proposal::whereKey($proposal->id)->lockForUpdate()->first();
            $active = PortalRobotSession::where('proposal_id', $proposal->id)->whereIn('status', PortalRobotSession::ACTIVE)->get()
                ->map(fn ($s) => self::refresh($s))->filter->isActive();
            if ($active->isNotEmpty()) {
                return 'active';
            }
            $today = PortalRobotSession::where('proposal_id', $proposal->id)->where('created_at', '>=', now()->subDay())->count();
            if ($today >= (int) config('portal_robot.stream.daily_limit', 6)) {
                return 'limit';
            }

            return PortalRobotSession::create([
                'uuid'              => (string) Str::uuid(),
                'proposal_id'       => $proposal->id,
                'account_holder_id' => $holder->id,
                'portal'            => $portal,
                'documents'         => $docs,
                'status'            => 'starting',
                'tab_key_hash'      => hash('sha256', $tabKey),
                'consent_version'   => $consentVersion,
                'consented_at'      => now(),
                'expires_at'        => now()->addMinutes((int) config('portal_robot.stream.session_minutes', 20)),
            ]);
        });
        if ($session === 'active') {
            return [null, 'Já há uma ligação a um portal aberta para este processo. Termina-a antes de abrir outra.', null];
        }
        if ($session === 'limit') {
            return [null, 'Chegaste ao número de tentativas de hoje. Podes carregar os documentos à mão ou tentar amanhã.', null];
        }

        // Ao serviço só vão ids técnicos: nem nomes, nem NIF, nem emails. O
        // titular vai como HMAC(segredo partilhado, NIF): o serviço compara-o
        // com o NIF da conta do portal sem nunca receber o do titular.
        $body = json_encode([
            'sid'         => $session->uuid,
            'nif_hmac'    => hash_hmac('sha256', $nif, PortalRobotSigner::secret()),
            'portal'      => $portal,
            'docs'        => $docs,
            // o cliente pediu estes documentos na página: emitir a certidão
            // de não dívida / predial negativa / declaração da SS é o pedido
            'allow_issue' => true,
        ]);
        $reason = null;
        try {
            $response = Http::withHeaders([
                PortalRobotSigner::HEADER => PortalRobotSigner::sign('POST', '/sessions', $body),
                'Accept'                  => 'application/json',
            ])->timeout(45)->withBody($body, 'application/json')->post(rtrim(config('portal_robot.stream.url'), '/') . '/sessions');
            if ($response->status() === 503) {
                $reason = 'busy';
            } elseif (! $response->successful()) {
                $reason = 'start_failed';
            }
        } catch (\Throwable $e) {
            $reason = 'service_unavailable';
            Log::warning('LF-1560: serviço de sessões dos portais indisponível', ['session' => $session->uuid, 'error' => class_basename($e)]);
        }

        if ($reason !== null) {
            DB::transaction(function () use ($session, $reason) {
                $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
                $s->forceFill(['status' => 'failed', 'reason' => $reason, 'finished_at' => $s->finished_at ?? now()])->save();
                // the service may already have reported this end (`closed`): one history row
                if ($s->exit_logged_at === null) {
                    $s->forceFill(['exit_logged_at' => now()])->save();
                    PortalRobotHistory::notOpened($s, now());
                }
            });

            return [null, self::REASON_LABELS[$reason], null];
        }
        $session->forceFill(['status' => 'waiting'])->save();

        return [$session, null, $tabKey];
    }

    /** MED-1: o separador que abriu a sessão apresenta o seu segredo. */
    public static function tabMatches(PortalRobotSession $session, ?string $tabKey): bool
    {
        return is_string($tabKey) && $tabKey !== '' && is_string($session->tab_key_hash)
            && hash_equals($session->tab_key_hash, hash('sha256', $tabKey));
    }

    /** O que a página precisa para se ligar: o WebSocket e um bilhete de uso único. */
    public static function stream(PortalRobotSession $session): ?array
    {
        if (! in_array($session->status, ['waiting', 'streaming'], true)) {
            return null;
        }

        return [
            'url'    => (string) config('portal_robot.stream.public_url'),
            'ticket' => PortalRobotSigner::ticket($session->uuid, null, substr((string) $session->tab_key_hash, 0, 16) ?: null),
        ];
    }

    public static function cancel(PortalRobotSession $session): void
    {
        if (! $session->isActive()) {
            return;
        }
        $session->forceFill(['status' => 'cancelled', 'reason' => 'cancelled_by_client', 'finished_at' => now()])->save();
        self::tellServiceToEnd($session, 10);
    }

    // -- callbacks do serviço -------------------------------------------------

    /** streaming | authenticated | failed. Devolve false quando a sessão já não aceita o evento. */
    public static function event(PortalRobotSession $session, string $kind, array $payload): bool
    {
        $after = null;
        $ok = DB::transaction(function () use ($session, $kind, $payload, &$after) {
            $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
            if (! $s || ! $s->isActive()) {
                return false;
            }
            switch ($kind) {
                case 'streaming':
                    if ($s->status === 'waiting') {
                        $s->forceFill(['status' => 'streaming'])->save();
                    }

                    return true;
                case 'authenticated':
                    $s->forceFill(['status' => 'collecting', 'authenticated_at' => now()])->save();
                    if ($s->entry_logged_at === null) {
                        $s->forceFill(['entry_logged_at' => now()])->save();
                        PortalRobotHistory::entry($s, $s->authenticated_at);
                    }

                    return true;
                case 'failed':
                    $reason = (string) ($payload['reason'] ?? '');
                    $reason = preg_match('/^[a-z_]{1,32}$/', $reason) ? $reason : 'robot_error';
                    $wasCollecting = $s->status === 'collecting' || ($payload['phase'] ?? null) === 'collecting';
                    $s->forceFill(['status' => 'failed', 'reason' => $reason, 'finished_at' => now()])->save();
                    // depois do login, o cliente e a gestora sabem que nada veio
                    $after = $wasCollecting ? $s : null;

                    return true;
            }

            return false;
        });

        if ($after) {
            self::fileResult($after, ['schema' => PortalRobotImportService::MANIFEST_SCHEMA, 'results' => array_map(
                fn ($doc) => ['doc' => $doc, 'status' => 'error', 'note' => $after->reason],
                (array) $after->documents
            )], []);
        }

        return $ok;
    }

    /**
     * O resultado do robô: o manifest e os PDFs (base64). Uma só vez por
     * sessão. Só os documentos que a sessão pediu entram.
     *
     * @return bool false quando a sessão já não aceita resultado
     */
    public static function result(PortalRobotSession $session, array $manifest, array $files): bool
    {
        $claimed = DB::transaction(function () use ($session) {
            $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
            if (! $s || ! $s->isActive()) {
                return null;
            }
            $s->forceFill(['status' => 'done', 'finished_at' => now()])->save();
            self::recordUnrecordedEntry($s);

            return $s;
        });
        if (! $claimed) {
            return false;
        }
        self::fileResult($claimed, $manifest, $files);

        return true;
    }

    /** Escreve a pasta do robô (como o `run.mjs --out`), arquiva, apaga a pasta, avisa o cliente. */
    private static function fileResult(PortalRobotSession $session, array $manifest, array $files): void
    {
        $proposal = Proposal::find($session->proposal_id);
        $holder = AccountHolder::find($session->account_holder_id);
        if (! $proposal || ! $holder) {
            return;
        }

        $wanted = (array) $session->documents;
        $results = [];
        foreach ((array) ($manifest['results'] ?? []) as $r) {
            if (is_array($r) && in_array($r['doc'] ?? null, $wanted, true)) {
                $results[] = $r;
            }
        }
        // o que o robô não devolveu de todo também é uma falha a avisar
        $returned = array_column($results, 'doc');
        foreach (array_diff($wanted, $returned) as $doc) {
            $results[] = ['doc' => $doc, 'status' => 'error', 'note' => 'not_returned'];
        }

        $dir = storage_path('app/private/portal-robot-tmp/' . $session->uuid);
        File::ensureDirectoryExists($dir, 0700);
        $run = null;
        try {
            foreach ($results as $r) {
                $name = $r['file'] ?? null;
                if (($r['status'] ?? null) !== 'ok' || ! is_string($name) || ! preg_match('/^[a-z0-9_]{1,60}\.pdf$/', $name)) {
                    continue;
                }
                $bytes = isset($files[$name]) && is_string($files[$name]) ? base64_decode($files[$name], true) : false;
                if ($bytes !== false) {
                    file_put_contents($dir . DIRECTORY_SEPARATOR . $name, $bytes);
                    chmod($dir . DIRECTORY_SEPARATOR . $name, 0600);
                }
            }
            file_put_contents($dir . DIRECTORY_SEPARATOR . PortalRobotImportService::MANIFEST, json_encode([
                'schema'   => PortalRobotImportService::MANIFEST_SCHEMA,
                'results'  => $results,
                // MED-2: os hashes do NIF da conta do portal, comparados no import
                'identity' => is_array($manifest['identity'] ?? null) ? $manifest['identity'] : null,
            ]));
            $run = PortalRobotImportService::import($proposal, $holder, $dir, null, 'session', autoSubmit: true);
        } catch (PortalRobotRefused $e) {
            // consentimento retirado: nada é escrito nos documentos; o histórico
            // e o email de fecho (LF-1628, André Q3 a) dizem que foi recusada
            $session->forceFill(['reason' => 'refused'])->save();
            PortalRobotHistory::refused($session, $e->reason, now());
        } catch (\Throwable $e) {
            Log::error('LF-1560: falha ao arquivar o resultado do robô', ['session' => $session->uuid, 'error' => class_basename($e) . ': ' . Str::limit($e->getMessage(), 200)]);
            $session->forceFill(['status' => 'failed', 'reason' => 'import_failed'])->save();
        } finally {
            File::deleteDirectory($dir);
        }

        if ($run) {
            $session->forceFill(['portal_robot_run_id' => $run->id])->save();
            if (self::refusalOf($run) !== null) {
                PortalRobotHistory::refused($session, self::refusalOf($run), now());
            }
        }
        // LF-1628: the client is told once the service reports the exit (closed()), not here —
        // unless that report already came while this was filing (a slow import)
        self::closeIfReported($session);
    }

    /** A run that filed nothing because the process (or the portal account) refused it. */
    private static function refusalOf(PortalRobotRun $run): ?string
    {
        if ($run->status === 'refused') {
            return $run->refusal ?? 'refused';
        }

        if ($run->status !== 'failed') {
            return null;
        }
        if (in_array($run->refusal, ['identity_mismatch', 'identity_unknown'], true)) {
            return $run->refusal;
        }
        // the service's own identity check flags every document instead (no run-level refusal)
        $outcomes = array_values(array_unique(array_column((array) $run->documents, 'outcome')));

        return count($outcomes) === 1 && in_array($outcomes[0], ['identity_mismatch', 'identity_unknown'], true) ? $outcomes[0] : null;
    }

    // -- LF-1628: the end of a session ----------------------------------------

    /**
     * The service's last callback: the session browser is destroyed. Writes
     * the exit to the history and sends the client email. A repeat (the
     * service retries) is a no-op that still answers OK.
     */
    public static function closed(PortalRobotSession $session, array $payload): bool
    {
        // the service's own end callback (`failed`) was lost: apply it first, as it would have been
        if ($session->fresh()?->isActive()) {
            $reason = (string) ($payload['reason'] ?? '');
            self::event($session, 'failed', [
                'reason' => preg_match('/^[a-z_]{1,32}$/', $reason) ? $reason : 'robot_error',
                'phase'  => ! empty($payload['entered']) ? 'collecting' : 'login',
            ]);
        }
        $logout = in_array($payload['logout'] ?? null, ['ok', 'failed', 'none'], true) ? $payload['logout'] : 'failed';
        $entered = ! empty($payload['entered']);

        DB::transaction(function () use ($session, $logout, $entered) {
            $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
            if ($s && $s->exit_logged_at === null && $s->logout_status === null) {
                if ($entered) {
                    self::recordUnrecordedEntry($s);
                }
                $s->forceFill(['logout_status' => $logout])->save();
            }
        });
        self::closeIfReported($session);

        return true;
    }

    /**
     * The robot was inside the portal (its result came, or `closed` says so)
     * but the `authenticated` callback never reached the platform: the legal
     * record still gets its entry row, without a made-up time. Called under the
     * session's row lock.
     */
    private static function recordUnrecordedEntry(PortalRobotSession $s): void
    {
        if ($s->authenticated_at !== null || $s->entry_logged_at !== null) {
            return;
        }
        $s->forceFill(['entry_logged_at' => now()])->save();
        PortalRobotHistory::entryUnrecorded($s);
    }

    /**
     * Writes the exit and emails the client once the service's report is in
     * and the result (if any) is filed. Called by closed() and at the end of
     * fileResult(): a `closed` that arrives while a slow import is still
     * filing (the service gave up waiting on `result` after 60 s) waits for
     * it, so the email never reads «nada obtido» for documents being filed.
     */
    public static function closeIfReported(PortalRobotSession $session): void
    {
        $closed = DB::transaction(function () use ($session) {
            $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
            if (! $s || $s->exit_logged_at !== null || $s->logout_status === null || self::filing($s)) {
                return null;
            }
            $s->forceFill(['exit_logged_at' => now()])->save();
            PortalRobotHistory::exit($s, $s->exit_logged_at);

            return $s;
        });
        if ($closed) {
            self::notifyClosed($closed);
        }
    }

    /** result() marked it done and fileResult() has not linked the run yet (it reads as running for 2 minutes). */
    private static function filing(PortalRobotSession $session): bool
    {
        return $session->status === 'done' && $session->portal_robot_run_id === null && $session->reason === null
            && $session->finished_at !== null && $session->finished_at->gt(now()->subMinutes(2));
    }

    /**
     * `portal-robot:sweep` (every minute), in two steps:
     *  1. a live session past the platform's ceiling is expired and the
     *     service is told to end it; its `closed` then writes the exit and
     *     sends the email as usual (with what the service really did);
     *  2. a finished session whose exit never came within 5 minutes is closed
     *     here — history «saída não confirmada» and the client email, which
     *     then cannot say the portal session was ended.
     *
     * @return int sessions expired or closed
     */
    public static function sweep(): int
    {
        $count = 0;
        $live = PortalRobotSession::query()->whereIn('status', PortalRobotSession::ACTIVE)
            ->where('expires_at', '<', now())->whereNull('exit_logged_at')->orderBy('id')->limit(50)->get();
        foreach ($live as $session) {
            $expired = DB::transaction(function () use ($session) {
                $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
                if (! $s || ! $s->isActive()) {
                    return null;
                }
                $s->forceFill(self::expiry($s))->save();

                return $s;
            });
            if ($expired) {
                // the hard lifetime of the session browser ends it anyway; this only makes it sooner
                self::tellServiceToEnd($expired, 5);
                $count++;
            }
        }

        $silent = PortalRobotSession::query()->whereNotIn('status', PortalRobotSession::ACTIVE)
            ->whereNull('exit_logged_at')->where('finished_at', '<', now()->subMinutes(self::CLOSED_GRACE_MINUTES))
            ->orderBy('id')->limit(50)->get();
        foreach ($silent as $session) {
            $closed = DB::transaction(function () use ($session) {
                $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
                if (! $s || $s->exit_logged_at !== null) {
                    return null;
                }
                $s->forceFill(['exit_logged_at' => now()])->save();
                // the service did report (it came while a filing never finished): that report stands
                $s->logout_status !== null
                    ? PortalRobotHistory::exit($s, $s->exit_logged_at)
                    : PortalRobotHistory::unconfirmed($s, $s->finished_at ?? $s->exit_logged_at);

                return $s;
            });
            if ($closed) {
                self::notifyClosed($closed);
                $count++;
            }
        }

        return $count;
    }

    private static function tellServiceToEnd(PortalRobotSession $session, int $timeout): void
    {
        if (! self::available()) {
            return;
        }
        $path = "/sessions/{$session->uuid}";
        try {
            Http::withHeaders([PortalRobotSigner::HEADER => PortalRobotSigner::sign('DELETE', $path, '')])
                ->timeout($timeout)->withBody('', 'application/json')->delete(rtrim(config('portal_robot.stream.url'), '/') . $path);
        } catch (\Throwable $e) {
            // o serviço fecha a sessão sozinho pelos seus tempos
        }
    }

    /**
     * The closure email to the holder, once per session, through Email
     * Settings (`funding_portal_documents_client`). What came, what to upload
     * by hand, the entry and exit times, and whether the portal session was
     * ended (André Q4 a, Q6 a: formal text, entry and exit HH:MM:SS).
     */
    private static function notifyClosed(PortalRobotSession $session): void
    {
        if (in_array($session->reason, self::NO_ACCESS, true)) {
            return;
        }
        $claimed = DB::transaction(function () use ($session) {
            $s = PortalRobotSession::whereKey($session->id)->lockForUpdate()->first();
            if (! $s || $s->client_notified_at !== null) {
                return null;
            }
            $s->forceFill(['client_notified_at' => now()])->save();

            return $s;
        });
        if (! $claimed) {
            return;
        }
        $proposal = Proposal::find($claimed->proposal_id);
        $holder = AccountHolder::find($claimed->account_holder_id);
        if (! $proposal || ! $holder) {
            return;
        }
        try {
            EmailNotificationService::send('funding_portal_documents_client', self::closureData($claimed, $proposal, $holder), $proposal, $holder->email);
        } catch (\Throwable $e) {
            Log::warning('LF-1628: falha ao enviar ao cliente o fecho da sessão do portal', ['proposal_id' => $proposal->id, 'session' => $claimed->uuid]);
        }
    }

    /** The email's data (also what a test reads). */
    public static function closureData(PortalRobotSession $session, Proposal $proposal, AccountHolder $holder): array
    {
        $run = $session->portal_robot_run_id ? PortalRobotRun::find($session->portal_robot_run_id) : null;
        if ($run) {
            [$obtained, $failed] = self::outcomeLines($run);
        } else {
            $obtained = [];
            $failed = array_map(fn ($doc) => PortalRobotImportService::DOC_LABELS[$doc] ?? $doc, (array) $session->documents);
        }
        $refusal = $session->reason === 'refused' ? 'rgpd_withdrawn' : ($run ? self::refusalOf($run) : null);
        $outcome = match (true) {
            $refusal !== null => 'refused',
            $obtained !== [] && $failed === [] => 'done',
            $obtained !== [] => 'partial',
            $session->status === 'expired' => 'expired',
            in_array($session->reason, ['cancelled_by_client', 'cancelled'], true) => 'cancelled',
            default => 'none',
        };
        // confirmed by the service: when it reported; otherwise when the session ended
        $closedAt = ($session->logout_status !== null ? $session->exit_logged_at : $session->finished_at) ?? $session->exit_logged_at ?? now();
        $entered = PortalRobotHistory::entered($session);

        return [
            'proposal_id'        => $proposal->id,
            'proposal_number'    => $proposal->number,
            'client_name'        => $holder->name,
            'portal_label'       => PortalRobotHistory::portal($session),
            'portal_in'          => PortalRobotHistory::in($session),
            'portal_of'          => PortalRobotHistory::of($session),
            'outcome'            => $outcome,
            'reason_label'       => $outcome === 'refused' ? (PortalRobotHistory::REFUSALS[$refusal] ?? PortalRobotHistory::REASONS['refused']) : PortalRobotHistory::reason($session->reason),
            // the entry was recorded without its time when the `authenticated` callback was lost (never made up)
            'entered_at'         => $session->authenticated_at !== null
                ? PortalRobotHistory::date($session->authenticated_at) . ' às ' . PortalRobotHistory::time($session->authenticated_at)
                : ($entered ? 'não registada' : null),
            'closed_at'          => PortalRobotHistory::time($closedAt),
            // only what the service confirmed: the robot logged out, or nobody was ever logged in
            'access_closed'      => $session->logout_status === 'ok' || (! $entered && $session->logout_status === 'none'),
            // the service reported the browser destroyed (null: the platform closed the session itself)
            'browser_confirmed'  => $session->logout_status !== null,
            'obtained_documents' => $obtained,
            'failed_documents'   => $failed,
            // a refusal by the process (closed, approved…) takes no upload; another portal account still can
            'can_upload'         => $outcome !== 'refused' || in_array($refusal, ['identity_mismatch', 'identity_unknown'], true),
            'docs_url'           => $proposal->docs_request_token && $proposal->isLinkAddressee($holder)
                ? route('public.docs.show', ['token' => $proposal->docs_request_token])
                : null,
        ];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    public static function outcomeLines(PortalRobotRun $run): array
    {
        $obtained = [];
        $failed = [];
        foreach ((array) $run->documents as $row) {
            $label = (PortalRobotImportService::DOC_LABELS[$row['doc']] ?? $row['doc']) . (! empty($row['part']) ? " ({$row['part']})" : '');
            if (in_array($row['outcome'], ['filed', 'duplicate'], true)) {
                $obtained[] = $label;
            } else {
                $failed[] = $label . ' — ' . (PortalRobotImportService::OUTCOME_LABELS[$row['outcome']] ?? 'não foi obtido');
            }
        }

        return [$obtained, $failed];
    }

    /**
     * The sessions the documents page shows (the latest per holder and portal,
     * last 24 h), without the uuid. Also what the page re-reads while one is
     * running (LF-1629, PortalRobotSessionController::index).
     *
     * @return list<array<string, mixed>>
     */
    public static function pageSessions(Proposal $proposal): array
    {
        return PortalRobotSession::where('proposal_id', $proposal->id)
            ->where('created_at', '>=', now()->subDay())
            ->orderByDesc('id')
            ->get()
            ->unique(fn ($s) => $s->account_holder_id . ':' . $s->portal)
            ->map(fn ($s) => self::payload($s) + ['holder_id' => $s->account_holder_id])
            ->values()
            ->all();
    }

    /**
     * O estado para a página (nunca nada do portal: só estados e textos
     * nossos). O uuid só vai a quem já tem o segredo do separador ($withId:
     * as respostas de start/show/ticket/cancel), nunca às props da página.
     */
    public static function payload(PortalRobotSession $session, bool $withId = false): array
    {
        self::refresh($session);
        $run = $session->portal_robot_run_id ? PortalRobotRun::find($session->portal_robot_run_id) : null;
        $byDoc = [];
        foreach ((array) $run?->documents as $row) {
            $byDoc[$row['doc']][] = $row;
        }
        // Live run 05/11/2026: result() marks the session done BEFORE fileResult() links
        // the run. While it files (seconds), the page keeps waiting instead of reading
        // every document as failed; two minutes without a run and it reads as failed again.
        $filing = $session->status === 'done' && ! $run && $session->reason === null
            && $session->finished_at !== null && $session->finished_at->gt(now()->subMinutes(2));
        $active = $session->isActive() || $filing;
        // LF-100687: a filed line follows its document. Once it is gone (the
        // client or the team removed it, or it was purged), «obtido e enviado»
        // would be false; the page says whether it is on offer again.
        $alive = self::aliveDocumentIds(collect((array) $run?->documents)
            ->filter(fn ($r) => in_array($r['outcome'] ?? null, ['filed', 'duplicate'], true) && ! empty($r['document_id']))
            ->pluck('document_id')->all());
        $documents = [];
        foreach ((array) $session->documents as $doc) {
            $rows = $byDoc[$doc] ?? [];
            $filedRows = collect($rows)->filter(fn ($r) => in_array($r['outcome'], ['filed', 'duplicate'], true));
            $state = $rows === [] ? ($active ? 'pending' : 'failed')
                : ($filedRows->isEmpty() ? 'failed'
                    : ($filedRows->contains(fn ($r) => in_array((int) ($r['document_id'] ?? 0), $alive, true)) ? 'filed' : 'removed'));
            $note = $state === 'failed' && $rows !== [] ? (PortalRobotImportService::OUTCOME_LABELS[$rows[0]['outcome']] ?? null) : null;
            $documents[] = [
                'doc'   => $doc,
                'label' => PortalRobotImportService::DOC_LABELS[$doc] ?? $doc,
                'state' => $state,
                'note'  => $note,
            ];
        }

        return ($withId ? ['id' => $session->uuid] : []) + [
            'portal'       => $session->portal,
            'portal_label' => self::PORTAL_LABELS[$session->portal] ?? $session->portal,
            'status'       => $session->status,
            'active'       => $active,
            'reason_label' => $session->reason ? (self::REASON_LABELS[$session->reason] ?? null) : null,
            'documents'    => $documents,
        ];
    }
}
