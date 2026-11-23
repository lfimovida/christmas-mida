<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use App\Notifications\WhatsappClientRepliedNotification;
use App\Services\EmailNotificationService;
use App\Services\WhatsAppMediaService;
use App\Services\WhatsAppService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Meta WhatsApp webhook (LF-152).
 *
 * Handles Meta's verification handshake (GET), reconciles per-message
 * delivery/read status (POST `statuses[]`) onto the WhatsAppMessage ledger
 * (Phase 1), and ingests inbound client messages (POST `messages[]`) into the
 * per-process conversation (Phase 2): text messages whose sender phone matches
 * a titular are attached to that titular's process (direction=inbound); every
 * other inbound (unknown number, unsupported type) lands in the
 * whatsapp_unmatched_messages holding table so nothing a client sends is lost.
 * Ingestion is idempotent on the Meta message id (wamid) — Meta redelivers.
 */
class WhatsAppWebhookController extends Controller
{
    /**
     * Longest hub_challenge we will ever echo. Meta's is a short numeric
     * nonce; the cap keeps this endpoint from being used to reflect an
     * arbitrary attacker-chosen payload back over our own domain.
     */
    private const MAX_CHALLENGE_LENGTH = 128;

    /**
     * GET — Meta's subscription verification handshake. Echoes back the
     * challenge when the mode + verify_token match our configured token.
     *
     * The echo is the one place this app returns caller-supplied bytes on a
     * public, unauthenticated-by-cookie route, so it is bounded (see
     * MAX_CHALLENGE_LENGTH) and served with nosniff: text/plain plus nosniff
     * means no browser will ever decide the reflected bytes are HTML.
     */
    public function verify(Request $request)
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = mb_substr((string) $request->query('hub_challenge', ''), 0, self::MAX_CHALLENGE_LENGTH);

        $expected = config('services.whatsapp.verify_token');

        if ($mode === 'subscribe' && $expected && hash_equals((string) $expected, (string) $token)) {
            return response($challenge, 200)
                ->header('Content-Type', 'text/plain')
                ->header('X-Content-Type-Options', 'nosniff');
        }

        return response('Forbidden', 403)->header('X-Content-Type-Options', 'nosniff');
    }

    /**
     * POST — status callbacks. Verifies Meta's payload signature, then updates
     * the matching WhatsAppMessage rows. Always returns 200 quickly so Meta does
     * not retry (webhook handlers must ack fast).
     */
    public function handle(Request $request)
    {
        if (! $this->signatureValid($request)) {
            Log::warning('WhatsApp webhook rejected — invalid signature');

            return response('Forbidden', 403);
        }

        // One try/catch PER ITEM, deliberately. Meta batches several messages
        // and statuses into a single POST and never retries a call we acked —
        // so a single malformed or unlucky item wrapped in one outer try/catch
        // silently destroyed every sibling in the same batch, permanently. The
        // 200 ack stays (Meta must not retry a payload we did consume), but the
        // blast radius of one failure is now that one item, and it is logged.
        foreach ($this->itemsOf($request) as [$kind, $item]) {
            try {
                $kind === 'status' ? $this->applyStatus($item) : $this->ingestInbound($item);
            } catch (\Throwable $e) {
                Log::warning('WhatsApp webhook item failed', [
                    'kind'  => $kind,
                    'wamid' => is_array($item) ? ($item['id'] ?? null) : null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Resposta fechada de propósito (LF-100371). A descarga dos ficheiros
        // corre depois desta resposta (dispatchAfterResponse, fila `sync`), e a
        // app corre em mod_php: aí o PHP só descarrega a resposta, não fecha a
        // ligação, e a Meta ficava à espera do fim de cada descarga — até 2
        // minutos por ficheiro. Com o tamanho declarado e «Connection: close»
        // o pedido da Meta termina aqui.
        $body = json_encode(['received' => true]);

        return response($body, 200, [
            'Content-Type'   => 'application/json',
            'Content-Length' => (string) strlen($body),
            'Connection'     => 'close',
        ]);
    }

    /**
     * Flatten Meta's entry→changes→value envelope into a single ordered list of
     * ['status'|'message', payload] pairs. Statuses of a change come first, as
     * before: a status can only refer to a row that already exists, so ordering
     * them ahead of the inbound ingestion of the same batch costs nothing.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function itemsOf(Request $request): array
    {
        $items = [];

        foreach ((array) $request->input('entry', []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (! is_array($change)) {
                    continue;
                }
                foreach ((array) ($change['value']['statuses'] ?? []) as $status) {
                    if (is_array($status)) {
                        $items[] = ['status', $status];
                    }
                }
                foreach ((array) ($change['value']['messages'] ?? []) as $message) {
                    if (is_array($message)) {
                        $items[] = ['message', $message];
                    }
                }
            }
        }

        return $items;
    }

    /** Outbound delivery lifecycle, in the order Meta walks it. */
    private const STATUS_RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /**
     * Update one WhatsAppMessage from a Meta status entry. Statuses can arrive
     * out of order and be redelivered — only advance the lifecycle
     * (sent → delivered → read), and always record a terminal failure.
     *
     * Scoped to direction=outbound: delivery receipts describe messages WE
     * sent. An inbound row carries status 'received', which is not on the
     * outbound ladder at all, so letting a status touch one could only ever
     * corrupt it — and the wamid space is shared between the two directions.
     *
     * A status Meta has not taught us (a future value, or junk) is logged and
     * ignored rather than written through: an unknown string in `status` would
     * otherwise land in the ledger and render as an unknown badge in the UI.
     */
    private function applyStatus(array $status): void
    {
        $waId = $status['id'] ?? null;
        $newStatus = $status['status'] ?? null;
        if (! $waId || ! $newStatus || ! is_string($waId) || ! is_string($newStatus)) {
            return;
        }

        // Every sector's sends (LF-100389: the insurance templates too).
        $message = WhatsAppMessage::allSectors()->where('wa_message_id', $waId)
            ->where('direction', 'outbound')
            ->first();
        if (! $message) {
            return;
        }

        // A failure is terminal, and has to be enforced rather than assumed.
        // 'failed' has no entry in STATUS_RANK, so the lookup below falls back
        // to 0 and ANY later sent/delivered/read callback outranks it — and Meta
        // both redelivers callbacks and delivers them out of order. The row then
        // read "Enviado" on the panel while `error` still held the reason it
        // never arrived, which is the one combination a gestor cannot make sense
        // of. (The local $rank this replaces became STATUS_RANK in phase 2.)
        if ($message->status === 'failed') {
            return;
        }

        if ($newStatus === 'failed') {
            $message->status = 'failed';
            $message->error = $status['errors'][0]['title'] ?? ($message->error ?? 'failed');
            $message->save();

            return;
        }

        if (! isset(self::STATUS_RANK[$newStatus])) {
            Log::info('WhatsApp status ignored — unknown value', ['status' => $newStatus]);

            return;
        }

        // Only move forward through the delivery lifecycle.
        if (self::STATUS_RANK[$newStatus] > (self::STATUS_RANK[$message->status] ?? 0)) {
            $message->status = $newStatus;
            $message->save();
        }
    }

    /**
     * Ingest one inbound client message (Phase 2). Idempotent on the wamid:
     * a message already in the ledger OR the holding table is skipped, so
     * Meta's webhook redeliveries are no-ops.
     */
    private function ingestInbound(array $message): void
    {
        $waId = $message['id'] ?? null;
        $from = $message['from'] ?? null;
        $type = $message['type'] ?? null;
        if (! $waId || ! $from) {
            return;
        }

        if (WhatsAppMessage::allSectors()->where('wa_message_id', $waId)->exists()
            || WhatsAppUnmatchedMessage::where('wa_message_id', $waId)->exists()) {
            return;
        }

        // Meta sends `from` as bare digits with the country code ("3519...").
        // Normalised through PhoneNumber so the sender and the holder side go
        // through exactly the same rules — the previous '+' . ltrim() shortcut
        // skipped the "00" access-prefix handling and produced a plausible but
        // wrong number for a "00351…" sender.
        $phone = PhoneNumber::fromInternationalDigits((string) $from);
        $body = $type === 'text' ? (string) ($message['text']['body'] ?? '') : null;

        // A sender we cannot normalise cannot be matched to anyone, so it is
        // held under its own reason. "unsupported_type" on a perfectly ordinary
        // text message would send whoever eventually reads this table (LF-1132)
        // looking for a media bug that is not there.
        if ($phone === null) {
            WhatsAppUnmatchedMessage::create([
                'wa_message_id' => $waId,
                'phone'         => $from,
                'message_type'  => $type,
                'body'          => $body,
                'reason'        => 'unreadable_phone',
            ]);
            Log::info('WhatsApp inbound held', ['wamid' => $waId, 'type' => $type, 'reason' => 'unreadable_phone']);

            return;
        }

        // Match FIRST, then decide what to do with the content.
        //
        // The type check used to come first, which meant a media message from a
        // titular we know perfectly well never reached his process: a client
        // photographing his Cartão de Cidadão — the single most likely thing a
        // person does on WhatsApp in a documents flow — got no error, and the
        // held row has no reader in the product. He believed he had sent it and
        // nobody at L&F ever learned it arrived.
        // A phone number is not a process identifier, and the same one can sit
        // on two live processes — the same client back for a second credit, or
        // a couple sharing a handset. When the client uses WhatsApp's "reply"
        // gesture, Meta tells us WHICH message he answered, and that message
        // knows its process: it is the client himself disambiguating, without
        // realising. Exact beats heuristic, so this is consulted first.
        // Sem resposta citada, manda a conversa (LF-100656): o processo que
        // enviou a última mensagem a este número. Só depois o telefone
        // declarado, que é texto livre e pode estar em vários processos.
        $ambiguous = false;
        $holder = $this->matchHolderByQuotedMessage($message, $phone)
            ?? $this->matchHolderByLastOutbound($phone)
            ?? $this->matchHolderByPhone($phone, $ambiguous);

        if (! $holder) {
            WhatsAppUnmatchedMessage::create([
                'wa_message_id' => $waId,
                'phone'         => $phone,
                'message_type'  => $type,
                'body'          => $body,
                // LF-100656: vários processos abertos e nenhum envio recente —
                // a gestora escolhe em «WhatsApp por associar».
                'reason'        => match (true) {
                    $ambiguous       => 'ambiguous_phone',
                    $type === 'text' => 'unmatched_phone',
                    default          => 'unsupported_type',
                },
            ]);
            // The number itself is personal data and is already stored on the
            // held row — repeating it in the application log would spread it to
            // a store with its own retention and its own readers (LF RGPD).
            Log::info('WhatsApp inbound held (no matching titular)', ['wamid' => $waId]);

            return;
        }

        $proposalId = $holder->fundingProposal?->proposal?->id;

        // A titular with no process behind him has nowhere to put the message:
        // the panel queries by proposal_id, so the row would exist and be
        // reachable from nothing. Hold it instead, where the retention sweep
        // can at least see it.
        //
        // Unreachable today and deliberately kept: account_holders
        // .funding_proposal_id and funding_proposals.proposal_id are both NOT
        // NULL, so the schema already guarantees the chain. This branch is what
        // stops a future relaxation of either column from quietly reintroducing
        // rows that no screen can reach — it has no test because the state
        // cannot be constructed.
        if (! $proposalId) {
            WhatsAppUnmatchedMessage::create([
                'wa_message_id' => $waId,
                'phone'         => $phone,
                'message_type'  => $type,
                'body'          => $body,
                'reason'        => 'holder_without_process',
            ]);
            Log::info('WhatsApp inbound held (titular has no process)', ['wamid' => $waId]);

            return;
        }

        // Processo «Recusado RGPD» ou com o consentimento retirado (LF-100656):
        // não aceita dados novos do cliente, como a associação manual
        // (WhatsAppUnmatchedController::associate) e a descarga de anexos.
        // A mensagem fica retida — com leitor e com a retenção de 90 dias — e
        // a gestora é avisada, sem o texto.
        if ($holder->fundingProposal->proposal->rgpdWithdrawn()) {
            WhatsAppUnmatchedMessage::create([
                'wa_message_id' => $waId,
                'phone'         => $phone,
                'message_type'  => $type,
                'body'          => $body,
                'reason'        => 'rgpd_refused',
            ]);
            Log::info('WhatsApp inbound held (process refused RGPD)', ['wamid' => $waId, 'proposal_id' => $proposalId]);
            self::alertRgpdRefused($proposalId);

            return;
        }

        // Imagem, documento, voz ou vídeo de um titular reconhecido (LF-100371):
        // a linha nasce «a guardar» e o ficheiro é descarregado depois de
        // respondermos à Meta (WhatsAppMediaService), com repetições. Só com o
        // interruptor do WhatsApp ligado e as credenciais presentes — sem eles
        // fica o marcador de sempre, que diz à gestora como pedir o ficheiro
        // pela via que funciona. O mesmo marcador é o que fica se a descarga
        // falhar de vez. Remetentes por associar nunca chegam aqui: os anexos
        // deles ficam retidos, sem descarga.
        $media = $type === 'text' ? null : self::mediaOf($message, (string) $type);
        $downloading = $media !== null
            && WhatsAppService::enabled()
            && WhatsAppService::configured();

        $conversationBody = match (true) {
            $type === 'text' => $body,
            $downloading     => WhatsAppMediaService::withCaption(
                WhatsAppMediaService::pendingNotice($media['type']),
                $media['caption']
            ),
            default          => self::mediaPlaceholder($type),
        };

        $row = WhatsAppMessage::create(array_merge([
            'direction'         => 'inbound',
            'wa_message_id'     => $waId,
            'phone'             => $phone,
            'type_key'          => null,
            'template_name'     => null,
            'body'              => $conversationBody,
            'status'            => 'received',
            'proposal_id'       => $proposalId,
            'account_holder_id' => $holder->id,
        ], $downloading ? [
            'media_type'            => $media['type'],
            'media_id'              => $media['id'],
            'media_status'          => WhatsAppMediaService::STATUS_PENDING,
            'media_mime'            => $media['mime'],
            'media_original_name'   => $media['filename'],
            'media_attempts'        => 0,
            // A 1.ª tentativa é a que corre depois desta resposta; o retry do
            // cron só a apanha se ela não acontecer (pedido morto a meio).
            'media_next_attempt_at' => now()->addMinutes(2),
        ] : []));

        if ($downloading) {
            WhatsAppMediaService::dispatchDownload($row->id);
        }

        // O aviso por email leva o que aconteceu, não o «a guardar…», que já
        // não é verdade quando alguém o lê.
        self::alertProcessOwners(
            $proposalId,
            $holder,
            $downloading
                ? WhatsAppMediaService::withCaption('[O cliente enviou ' . WhatsAppMediaService::kindLabel($media['type']) . ' por WhatsApp.]', $media['caption'])
                : $conversationBody
        );
    }

    /**
     * O ficheiro de uma mensagem com anexo, como a Meta o descreve:
     * `{type: "image", image: {id, mime_type, sha256, caption}}`, e no documento
     * também `filename`. A voz chega como `audio` (com `voice: true`); o tipo
     * `voice` antigo é lido da mesma maneira.
     *
     * Null para o que não descarregamos (autocolantes, localizações, contactos)
     * ou quando o id não é o número que a Meta usa — esse nunca entra num URL.
     *
     * @return array{type: string, id: string, mime: ?string, filename: ?string, caption: ?string}|null
     */
    private static function mediaOf(array $message, string $type): ?array
    {
        $mediaType = $type === 'voice' ? 'audio' : $type;
        if (! in_array($mediaType, WhatsAppMediaService::DOWNLOADABLE_TYPES, true)) {
            return null;
        }

        $payload = $message[$type] ?? null;
        if (! is_array($payload) || ! WhatsAppMediaService::validMediaId($payload['id'] ?? null)) {
            return null;
        }

        $caption = is_string($payload['caption'] ?? null) ? trim($payload['caption']) : '';
        $mime = WhatsAppMediaService::normaliseMime(is_string($payload['mime_type'] ?? null) ? $payload['mime_type'] : null);

        return [
            'type'     => $mediaType,
            'id'       => $payload['id'],
            'mime'     => $mime !== '' ? mb_substr($mime, 0, 100) : null,
            'filename' => $mediaType === 'document' && is_string($payload['filename'] ?? null)
                ? WhatsAppMediaService::safeDisplayName($payload['filename'])
                : null,
            'caption'  => $caption !== '' ? $caption : null,
        ];
    }

    /**
     * Tell whoever handles the process that the client wrote — and by when they
     * can answer.
     *
     * The clock is the whole point. Meta only allows a free-text answer for 24
     * hours after the client's message; a question that arrives on a Friday
     * evening and is read on Monday can no longer be answered on this channel at
     * all. Before this, an inbound message was stored and nothing else: it sat
     * in the process until somebody opened the page for an unrelated reason.
     *
     * Recipients are resolved here rather than by EmailNotificationService's
     * automatic resolution, which reads a single field: we need two people, the
     * assigned Gestor(a) de Crédito AND the responsible consultant (the
     * assignee, or the creator when there is none). The type row still governs
     * whether this goes out at all — the house rule is that every email passes
     * through Definições de Email.
     *
     * Failure here must never cost us the message: a throw inside the webhook
     * makes Meta retry the whole delivery, and the row is already written.
     */
    private static function alertProcessOwners(?int $proposalId, AccountHolder $holder, string $body): void
    {
        try {
            if (!$proposalId) {
                return;
            }

            // LF-1462: sino (agrupado, sem o texto do cliente) e email — quem,
            // quando e com que acesso decide o serviço. A verificação de acesso
            // faz uma consulta por destinatário e a fila de produção é
            // síncrona. O defer() corre depois do controlador (e depois de cada
            // job numa fila assíncrona) mas, em mod_php (php:8.2-apache), não
            // liberta a Meta por si: a resposta só fecha quando o script acaba.
            // O que fecha a resposta cedo é o handle(): Content-Length +
            // Connection: close à mão (LF-100371), e o mod_deflate da imagem
            // não comprime application/json. Medido em php:8.2-apache (revisão
            // do #571, 07/10): a Meta recebe o 200 em ~7 ms, com ou sem gzip.
            // ReleaseClientEarly acrescenta só proteção: ignore_user_abort,
            // para o alerta correr até ao fim se a Meta fechar a ligação, e
            // no-gzip por garantia se a configuração do Apache mudar
            // (LF-100489).
            \App\Support\ReleaseClientEarly::releaseThisResponse();
            $holderName = $holder->name;
            defer(function () use ($proposalId, $holderName, $body) {
                try {
                    \App\Services\WhatsAppInboundAlertService::alert($proposalId, $holderName, $body);
                } catch (\Throwable $e) {
                    Log::warning('Failed to alert the process owners of an inbound WhatsApp: ' . $e->getMessage(), [
                        'proposal_id' => $proposalId,
                    ]);
                }
            }, always: true);
        } catch (\Throwable $e) {
            Log::warning('Failed to alert the process owners of an inbound WhatsApp: ' . $e->getMessage(), [
                'proposal_id' => $proposalId,
            ]);
        }
    }

    /**
     * LF-100656: o cliente escreveu num processo recusado por RGPD. Mesmo
     * caminho do alertProcessOwners (depois da resposta à Meta, nunca lança).
     */
    private static function alertRgpdRefused(int $proposalId): void
    {
        try {
            \App\Support\ReleaseClientEarly::releaseThisResponse();
            defer(function () use ($proposalId) {
                try {
                    \App\Services\WhatsAppInboundAlertService::alertRgpdRefused($proposalId);
                } catch (\Throwable $e) {
                    Log::warning('Failed to alert about an inbound WhatsApp on an RGPD-refused process: ' . $e->getMessage(), [
                        'proposal_id' => $proposalId,
                    ]);
                }
            }, always: true);
        } catch (\Throwable $e) {
            Log::warning('Failed to alert about an inbound WhatsApp on an RGPD-refused process: ' . $e->getMessage(), [
                'proposal_id' => $proposalId,
            ]);
        }
    }

    /**
     * What the conversation shows for an inbound message whose file we do not
     * store — a sticker, a location, or any attachment while the WhatsApp
     * switch or the Meta credentials are off — written for the gestor who is
     * reading the thread, in the words she would use to answer it. A download
     * that fails for good ends on the same advice
     * (WhatsAppMediaService::failedNotice).
     */
    public static function mediaPlaceholder(?string $type): string
    {
        $what = WhatsAppMediaService::kindLabel($type);

        return "[O cliente enviou {$what} por WhatsApp. O ficheiro ainda não é guardado na plataforma — "
            . 'pede-lhe o envio pela página de documentos do processo.]';
    }

    /**
     * Find the titular whose stored (free-text) phone normalises to the same
     * E.164 number as the sender. Stored phones are free-text ("912 345 678",
     * "+351 91..."), so the comparison happens in PHP via PhoneNumber::toE164,
     * scanning newest holders first — when the same client has more than one
     * process, the conversation attaches to the most recent one. Inbound
     * messages are rare events, so the chunked scan is acceptable.
     *
     * The scan runs to completion instead of stopping at the first hit: same
     * order of cost, and it is what lets an ambiguous number be RECORDED rather
     * than silently resolved.
     *
     * The eager load is NOT an optimisation, it is the correctness of this
     * whole endpoint. AppServiceProvider calls Model::preventLazyLoading()
     * outside production, and Builder::hydrate() only arms that guard on
     * models from a hydrate that returned MORE THAN ONE row — so reading
     * $holder->fundingProposal lazily works with one holder in the table and
     * throws LazyLoadingViolationException on any real database. Because the
     * webhook is a best-effort acker, that exception was swallowed and Meta,
     * seeing a 200, never retried: every inbound message on dev and staging
     * was lost in silence. Load the chain up front and there is nothing to
     * violate.
     */
    /**
     * The titular of the message the client replied to, when he replied to one.
     *
     * `context.id` is the wamid of the quoted message, and every message we
     * send is stored with its process and its titular — so a reply resolves to
     * a process EXACTLY, with no guessing at all. Absent on a message typed
     * from scratch, which is why this returns null rather than deciding.
     *
     * The phone still has to match a titular of that same process: a quoted
     * wamid is not proof of who is holding the handset, and attaching a
     * stranger's message to a process because he was forwarded one of our
     * messages would be worse than not matching at all.
     */
    private function matchHolderByQuotedMessage(array $message, string $phone): ?AccountHolder
    {
        $quotedId = data_get($message, 'context.id');
        if (! $quotedId) {
            return null;
        }

        // LF-100389: a quoted insurance/real-estate message never routes to a
        // credit holder (the model's default scope reads credit only).
        $quoted = WhatsAppMessage::where('wa_message_id', $quotedId)->first();
        if (! $quoted?->proposal_id) {
            return null;
        }

        $holder = $this->holderOfProcessWithPhone($quoted->proposal_id, $phone);
        if ($holder) {
            Log::info('WhatsApp inbound matched by quoted message', [
                'wamid'       => $message['id'] ?? null,
                'proposal_id' => $quoted->proposal_id,
            ]);
        }

        return $holder;
    }

    /**
     * LF-100656 — a resposta vai para o processo que enviou a última mensagem
     * a este número, dentro de `services.whatsapp.reply_routing_days`.
     *
     * O telefone declarado é texto livre, sem verificação nem unicidade: um
     * titular novo com o mesmo número (plantado ou não) passava a receber as
     * mensagens do dono do número. Um envio nosso, pelo contrário, é uma
     * conversa que existe: é a ela que o cliente responde. Só conta um envio
     * que saiu de facto (sent/delivered/read): um falhado, retido pelo
     * ambiente de testes ou parado em `queued` nunca chegou ao cliente.
     *
     * Como na resposta citada, o número ainda tem de ser de um titular desse
     * processo: se entretanto mudou, a mensagem segue as regras do telefone.
     *
     * Só manda se esse processo está vivo: um processo fechado nunca rouba a
     * mensagem a um vivo (num telemóvel partilhado, o outro titular pode ter o
     * seu processo aberto), por isso aí seguem as regras do telefone. A exceção
     * é o processo recusado por RGPD: volta daqui para a mensagem ficar retida
     * e a gestora ser avisada, em vez de ir parar a outro processo.
     */
    private function matchHolderByLastOutbound(string $phone): ?AccountHolder
    {
        $days = max((int) config('services.whatsapp.reply_routing_days', 30), 1);

        // Only a conversation a PERSON had with this number binds (André, 12/11,
        // option B). An automatic template does not: typing someone's number on
        // another process with the opt-in ticked makes the platform send the RGPD
        // request there on its own, and that send would then pull the owner's
        // replies into that process. A message a person tied to a process from
        // «WhatsApp por associar» (user_id set by the association) counts as
        // that conversation too, so the next messages follow it.
        // LF-100389: only credit conversations bind (default scope: the team
        // panels of insurance and real estate share the table and may use the
        // same phone).
        $last = WhatsAppMessage::where('phone', $phone)
            ->whereNotNull('proposal_id')
            ->where(function ($q) {
                $q->where(fn ($q) => $q->where('direction', 'outbound')
                    ->where('type_key', WhatsAppService::MANUAL_REPLY_TYPE)
                    ->whereIn('status', self::DELIVERED_STATUSES))
                    ->orWhere(fn ($q) => $q->where('direction', 'inbound')
                        ->whereNotNull('user_id'));
            })
            ->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        if (! $last) {
            return null;
        }

        $holder = $this->holderOfProcessWithPhone($last->proposal_id, $phone);
        if (! $holder) {
            return null;
        }

        $proposal = $holder->fundingProposal->proposal;
        if (! self::isLiveProcess($proposal) && ! $proposal->rgpdWithdrawn()) {
            return null;
        }

        Log::info('WhatsApp inbound matched by the last message we sent', ['proposal_id' => $last->proposal_id]);

        return $holder;
    }

    /** LF-100656: estados de um envio que chegou a sair para o cliente. */
    private const DELIVERED_STATUSES = ['sent', 'delivered', 'read'];

    /**
     * Processo vivo = estágio não terminal. Terminal stages are the ones
     * Proposal::STAGE_TO_PENDING_SIDE maps to null, so this follows the same
     * definition the rest of the app uses and cannot drift from it.
     */
    private static function isLiveProcess(?Proposal $proposal): bool
    {
        $stage = $proposal?->stage;

        // array_key_exists, not ??: a terminal stage maps to NULL, and
        // `?? 'unknown'` turns exactly the value we are looking for into a
        // miss — every closed process read as live.
        return $stage !== null
            && (! array_key_exists($stage, Proposal::STAGE_TO_PENDING_SIDE)
                || Proposal::STAGE_TO_PENDING_SIDE[$stage] !== null);
    }

    /** O titular desse processo cujo telefone é este número (o mais recente, se forem dois). */
    private function holderOfProcessWithPhone(int $proposalId, string $phone): ?AccountHolder
    {
        $holders = AccountHolder::with('fundingProposal.proposal')
            ->whereHas('fundingProposal', fn ($q) => $q->where('proposal_id', $proposalId))
            ->orderByDesc('id')
            ->get();

        foreach ($holders as $holder) {
            if (PhoneNumber::toE164($holder->phone_number) === $phone) {
                return $holder;
            }
        }

        return null;
    }

    /**
     * @param  bool  $ambiguous  Sai true quando o número está em mais de um
     *                           processo aberto (LF-100656): nesse caso devolve
     *                           null e a mensagem vai para a fila.
     */
    private function matchHolderByPhone(string $phone, bool &$ambiguous = false): ?AccountHolder
    {
        $matches = [];

        AccountHolder::with('fundingProposal.proposal')
            ->whereNotNull('phone_number')
            ->where('phone_number', '!=', '')
            ->orderByDesc('id')
            ->chunk(500, function ($holders) use (&$matches, $phone) {
                foreach ($holders as $holder) {
                    if (PhoneNumber::toE164($holder->phone_number) === $phone) {
                        $matches[] = $holder;
                    }
                }
            });

        if ($matches === []) {
            return null;
        }

        // A closed process must never steal a message from a live one. Picking
        // "the most recent" alone did exactly that: a credit deeded last month
        // outranks the one being worked on today, and the message lands where
        // nobody is looking — the quietest possible failure (isLiveProcess).
        $live = array_values(array_filter($matches, fn ($h) => self::isLiveProcess($h->fundingProposal?->proposal)));

        if ($live !== [] && count($live) !== count($matches)) {
            Log::info('WhatsApp inbound: closed processes skipped in favour of a live one', [
                'wamid_holder_ids' => array_map(fn ($h) => $h->id, $live),
            ]);
        }

        if ($live !== []) {
            $matches = $live;
        }

        // LF-100656: o mesmo número em mais de um processo ABERTO, sem envio
        // recente que diga a qual o cliente responde (matchHolderByLastOutbound),
        // já não se resolve pelo titular mais recente: o telefone é declarado,
        // não verificado, e o mais recente pode ser um número plantado noutro
        // processo. A mensagem vai para «WhatsApp por associar» e a gestora
        // escolhe. Dois titulares do MESMO processo no mesmo telemóvel (um
        // casal) não são ambiguidade: o processo é um só.
        $openProcesses = array_unique(array_map(fn ($h) => $h->fundingProposal?->proposal?->id, $live));
        if (count($openProcesses) > 1) {
            $ambiguous = true;
            Log::info('WhatsApp inbound matched more than one open process — held for the credit team', [
                'holder_ids' => array_map(fn ($h) => $h->id, $live),
            ]);

            return null;
        }

        // More than one titular on the same handset is ordinary — a couple
        // sharing a number, or the same client returning for a second credit.
        // The newest still wins, but it is recorded: silently attaching a
        // client's message to one of two live processes, with no trace that
        // there was a choice, is how a gestor ends up answering about the wrong
        // one. The wamid identifies the message without logging the number,
        // which is personal data and already stored on the row.
        if (count($matches) > 1) {
            Log::info('WhatsApp inbound matched more than one titular — attached to the most recent', [
                'holder_ids' => array_map(fn ($h) => $h->id, $matches),
            ]);
        }

        return $matches[0];
    }

    /** Verify Meta's X-Hub-Signature-256 HMAC over the raw request body. */
    private function signatureValid(Request $request): bool
    {
        $secret = config('services.whatsapp.app_secret');
        // With no app secret configured the endpoint stays closed — we never
        // accept unauthenticated status updates.
        if (empty($secret)) {
            return false;
        }

        $signature = $request->header('X-Hub-Signature-256');
        if (empty($signature)) {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }
}
