<?php

namespace App\Services;

use App\Jobs\DownloadWhatsAppMedia;
use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Ficheiros na conversa WhatsApp do processo (LF-100371).
 *
 * Recebido: o webhook grava a mensagem com media_status = pending e pede a
 * descarga (DownloadWhatsAppMedia). A descarga segue o caminho da Meta — id do
 * ficheiro → GET /{media-id} com o token → URL de curta duração → GET desse URL
 * com o mesmo token — e grava os bytes no disco privado, em
 * whatsapp/{proposal_id}/{uuid}.{ext}. O nome do ficheiro no disco é sempre
 * nosso; o nome que o cliente deu ao documento fica só na coluna, para mostrar.
 *
 * Tentativas: guardadas na própria linha (media_attempts / media_next_attempt_at)
 * e não na fila. Em dev e em prod a fila é `sync` sem worker, por isso o
 * `$tries` de um job nunca repetiria nada; aqui uma falha de rede, um 5xx ou um
 * 429 marca a próxima tentativa e o `whatsapp:retry-media` (de 5 em 5 minutos)
 * volta a pedir a descarga. Uma recusa (tipo, tamanho, conteúdo) é definitiva.
 *
 * Tudo atrás do interruptor do WhatsApp (WhatsAppService::enabled) e das
 * credenciais: sem eles nada é descarregado nem enviado.
 */
class WhatsAppMediaService
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_STORED = 'stored';
    public const STATUS_FAILED = 'failed';
    public const STATUS_REFUSED = 'refused';
    public const STATUS_PURGED = 'purged';

    /** Diretoria no disco privado; uma subpasta por processo. */
    public const DIRECTORY = 'whatsapp';

    /** Tentativas de descarga antes de desistir (a 1.ª incluída). */
    public const MAX_ATTEMPTS = 5;

    /** Minutos até à tentativa seguinte, depois da 1.ª, 2.ª, 3.ª e 4.ª falha. */
    public const BACKOFF_MINUTES = [1, 5, 30, 120];

    /**
     * Quanto tempo uma tentativa «segura» a linha. Uma descarga de 100 MB cabe
     * folgadamente; se o processo morrer a meio, a linha volta a ficar
     * disponível para o retry depois disto.
     */
    public const LEASE_MINUTES = 15;

    /** Quantos dias se continua a tentar com o token recusado (401/403). */
    public const AUTH_RETRY_DAYS = 7;

    /** Os tipos de mensagem da Meta cujo ficheiro descarregamos. */
    public const DOWNLOADABLE_TYPES = ['image', 'document', 'audio', 'video'];

    /**
     * Limites da Meta, em bytes (Cloud API, «Supported media types»). Um
     * ficheiro acima disto não devia existir; se a Meta disser que existe, ou os
     * bytes passarem disto a meio da descarga, é recusado.
     */
    public const MAX_BYTES = [
        'image'    => 5 * 1024 * 1024,
        'document' => 100 * 1024 * 1024,
        'audio'    => 16 * 1024 * 1024,
        'video'    => 16 * 1024 * 1024,
    ];

    /**
     * Tipos MIME aceites por tipo de mensagem → extensões aceites. A 1.ª
     * extensão é a que damos ao ficheiro no disco.
     *
     * Um «document» aceita também JPEG/PNG: o WhatsApp deixa enviar uma
     * fotografia «como ficheiro», que é exatamente o que um cliente faz com o
     * cartão de cidadão para não perder qualidade.
     */
    private const ALLOWED = [
        'image' => [
            'image/jpeg' => ['jpg', 'jpeg'],
            'image/png'  => ['png'],
        ],
        'document' => [
            'application/pdf' => ['pdf'],
            'image/jpeg'      => ['jpg', 'jpeg'],
            'image/png'       => ['png'],
            'text/plain'      => ['txt'],
            'application/msword' => ['doc'],
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
            'application/vnd.ms-excel' => ['xls'],
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
            'application/vnd.ms-powerpoint' => ['ppt'],
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
        ],
        'audio' => [
            'audio/ogg'  => ['ogg', 'opus'],
            'audio/mpeg' => ['mp3'],
            'audio/mp4'  => ['m4a', 'mp4'],
            'audio/aac'  => ['aac'],
            'audio/amr'  => ['amr'],
        ],
        'video' => [
            'video/mp4'  => ['mp4'],
            'video/3gpp' => ['3gp'],
        ],
    ];

    /**
     * O que pode abrir no browser em vez de ser descarregado. Tudo o resto sai
     * como anexo, com application/octet-stream se o tipo não for um destes.
     */
    public const INLINE_MIMES = [
        'image/jpeg', 'image/png', 'application/pdf',
        'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr',
        'video/mp4', 'video/3gpp',
    ];

    /**
     * O que «Guardar como documento» aceita: as mesmas regras do upload de
     * documentos do processo (pdf/jpg/png, 16 MB — uploadDocument).
     */
    public const DOCUMENT_MIMES = ['application/pdf', 'image/jpeg', 'image/png'];
    public const DOCUMENT_MAX_BYTES = 16 * 1024 * 1024;

    /**
     * Anexo enviado pela gestora: um PDF ou uma imagem, dentro dos limites da
     * Meta para cada um.
     */
    public const SEND_MIMES = [
        'application/pdf' => ['type' => 'document', 'max' => 100 * 1024 * 1024],
        'image/jpeg'      => ['type' => 'image', 'max' => 5 * 1024 * 1024],
        'image/png'       => ['type' => 'image', 'max' => 5 * 1024 * 1024],
    ];

    /** Onde a Meta serve os ficheiros. O token só é enviado para estes. */
    private const MEDIA_HOST_SUFFIXES = ['.fbsbx.com', '.facebook.com', '.whatsapp.net', '.fbcdn.net'];

    /** Motivos de recusa, com a frase que a conversa mostra. */
    public const REFUSAL_REASONS = [
        'type_not_allowed'   => 'o tipo de ficheiro não é aceite',
        'too_large'          => 'o ficheiro excede o tamanho máximo',
        'extension_mismatch' => 'a extensão do ficheiro não corresponde ao tipo',
        'content_mismatch'   => 'o conteúdo do ficheiro não corresponde ao tipo indicado',
        'executable'         => 'o ficheiro parece ser um programa ou um script',
        'macro'              => 'o documento contém macros',
        'empty'              => 'o ficheiro está vazio',
    ];

    // ------------------------------------------------------------------
    // Receber
    // ------------------------------------------------------------------

    /**
     * Um id de ficheiro da Meta. Numérico; qualquer outra coisa é recusada
     * antes de entrar num URL da Graph API (um «../me» ou um «?fields=» mudaria
     * o pedido que fazemos com o nosso token).
     */
    public static function validMediaId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^\d{1,64}\z/', $id) === 1;
    }

    /** Tipo MIME sem parâmetros e em minúsculas («audio/ogg; codecs=opus» → «audio/ogg»). */
    public static function normaliseMime(?string $mime): string
    {
        return strtolower(trim(explode(';', (string) $mime)[0]));
    }

    /**
     * O nome que o cliente deu ao ficheiro, reduzido a algo que se pode mostrar
     * e pôr num Content-Disposition: sem diretorias, sem caracteres de controlo,
     * 200 caracteres no máximo. Nunca é usado como caminho no disco.
     */
    public static function safeDisplayName(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]+/u', '', $name) ?? '';
        $name = trim($name, " .\t");
        if ($name === '') {
            return null;
        }

        return mb_substr($name, 0, 200);
    }

    /** Pede a descarga: depois da resposta ao webhook com `sync`, na fila se houver uma. */
    public static function dispatchDownload(int $messageId): void
    {
        if (config('queue.default') === 'sync') {
            DownloadWhatsAppMedia::dispatchAfterResponse($messageId);

            return;
        }

        DownloadWhatsAppMedia::dispatch($messageId);
    }

    /**
     * Linhas à espera cuja próxima tentativa já chegou — o que o
     * `whatsapp:retry-media` volta a pedir.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    public static function dueForRetry(int $limit = 50)
    {
        return WhatsAppMessage::allSectors()->where('media_status', self::STATUS_PENDING)
            ->whereNotNull('proposal_id')
            // Só o que claim() aceita: uma linha que já gastou as tentativas e
            // ficou presa (processo morto a meio da última) é de
            // finishAbandoned(), e aqui ocuparia um lugar do limite para sempre.
            ->where('media_attempts', '<', self::MAX_ATTEMPTS)
            ->where(fn ($q) => $q->whereNull('media_next_attempt_at')->orWhere('media_next_attempt_at', '<=', now()))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');
    }

    /**
     * Linhas `pending` que já gastaram as tentativas e cuja última reserva
     * expirou — o processo que as tinha morreu a meio (deploy, reinício). Sem
     * isto ficavam a dizer «a guardar…» para sempre. Devolve quantas fechou.
     */
    public static function finishAbandoned(): int
    {
        $rows = WhatsAppMessage::allSectors()->where('media_status', self::STATUS_PENDING)
            ->where('media_attempts', '>=', self::MAX_ATTEMPTS)
            ->where(fn ($q) => $q->whereNull('media_next_attempt_at')->orWhere('media_next_attempt_at', '<=', now()))
            ->get();

        foreach ($rows as $row) {
            self::finishFailed($row, 'lease_expired');
        }

        return $rows->count();
    }

    /**
     * Uma tentativa de descarga. Nunca lança: com a fila `sync` corre dentro do
     * pedido do webhook (depois da resposta), e o resultado fica sempre na linha.
     */
    public static function attempt(int $messageId): void
    {
        try {
            if (! WhatsAppService::enabled() || ! WhatsAppService::configured()) {
                return;
            }

            if (! self::claim($messageId)) {
                return;
            }

            $message = WhatsAppMessage::allSectors()->find($messageId);
            if (! $message || ! $message->proposal_id || ! self::validMediaId($message->media_id)) {
                if ($message) {
                    self::finishFailed($message, 'invalid_media_id');
                }

                return;
            }

            // Consentimento retirado entretanto: não há nada a ir buscar. A
            // linha fica como a retirada a teria deixado, e não volta a tentar.
            $stage = Proposal::whereKey($message->proposal_id)->value('stage');
            if ($stage === null || $stage === 'Recusado RGPD') {
                WhatsAppMessage::allSectors()->whereKey($message->id)->update(self::PURGED_COLUMNS + ['updated_at' => now()]);

                return;
            }

            self::download($message);
        } catch (\Throwable $e) {
            Log::warning('WhatsApp media: tentativa falhou com uma exceção', [
                'message_id' => $messageId,
                'error'      => $e->getMessage(),
            ]);
            $message = WhatsAppMessage::allSectors()->find($messageId);
            if ($message && $message->media_status === self::STATUS_PENDING) {
                self::retryLater($message, 'exception');
            }
        }
    }

    /**
     * Reserva a linha para esta tentativa, de forma atómica: o retry do cron e
     * a descarga pedida pelo webhook podem chegar ao mesmo tempo, e só um deles
     * pode descarregar. Quem reserva empurra a próxima tentativa para daqui a
     * LEASE_MINUTES e conta a tentativa já (um processo que morra a meio conta).
     */
    private static function claim(int $messageId): bool
    {
        return WhatsAppMessage::allSectors()->whereKey($messageId)
            ->where('media_status', self::STATUS_PENDING)
            ->where('media_attempts', '<', self::MAX_ATTEMPTS)
            // A 1.ª tentativa (a do webhook) não espera pela hora marcada: essa
            // hora é a folga que impede o cron de lhe passar à frente.
            ->where(fn ($q) => $q->where('media_attempts', 0)
                ->orWhereNull('media_next_attempt_at')
                ->orWhere('media_next_attempt_at', '<=', now()))
            ->update([
                'media_attempts'        => DB::raw('media_attempts + 1'),
                'media_next_attempt_at' => now()->addMinutes(self::LEASE_MINUTES),
                'updated_at'            => now(),
            ]) === 1;
    }

    private static function download(WhatsAppMessage $message): void
    {
        $version = config('services.whatsapp.api_version', 'v21.0');
        $token = (string) config('services.whatsapp.token');

        // 1. Onde está o ficheiro, e o que a Meta diz dele.
        try {
            $info = Http::withToken($token)
                ->timeout(15)
                ->get("https://graph.facebook.com/{$version}/{$message->media_id}");
        } catch (ConnectionException) {
            self::retryLater($message, 'connection');

            return;
        }

        if (! $info->successful()) {
            self::afterHttpFailure($message, $info->status());

            return;
        }

        $url = (string) data_get($info->json(), 'url', '');
        if (! self::isMetaMediaUrl($url)) {
            // O token nunca sai para um anfitrião que não seja da Meta.
            self::finishFailed($message, 'bad_media_url');

            return;
        }

        $type = (string) $message->media_type;
        $mime = self::normaliseMime(data_get($info->json(), 'mime_type') ?: $message->media_mime);
        $declaredSize = data_get($info->json(), 'file_size');
        $expectedSha = strtolower((string) data_get($info->json(), 'sha256', ''));

        $refusal = self::refusalForDeclared($type, $mime, $message->media_original_name, is_numeric($declaredSize) ? (int) $declaredSize : null);
        if ($refusal !== null) {
            self::finishRefused($message, $refusal, $mime);

            return;
        }

        // 2. Os bytes, para um ficheiro temporário, com o limite aplicado
        //    durante a leitura — um Content-Length mentiroso não nos faz ler
        //    100 MB a mais.
        $tmp = tempnam(sys_get_temp_dir(), 'wamedia');
        try {
            try {
                $response = Http::withToken($token)
                    ->timeout(120)
                    ->withOptions(['stream' => true, 'allow_redirects' => false])
                    ->get($url);
            } catch (ConnectionException) {
                self::retryLater($message, 'connection');

                return;
            }

            if (! $response->successful()) {
                self::afterHttpFailure($message, $response->status());

                return;
            }

            $limit = self::MAX_BYTES[$type];
            $written = self::streamToFile($response->toPsrResponse()->getBody(), $tmp, $limit);
            if ($written === null) {
                self::finishRefused($message, 'too_large', $mime);

                return;
            }
            if ($written === 0) {
                self::finishRefused($message, 'empty', $mime);

                return;
            }

            $sha = hash_file('sha256', $tmp);
            // A Meta publica o sha256 do ficheiro: um valor diferente é uma
            // descarga truncada ou corrompida, e vale outra tentativa.
            if ($expectedSha !== '' && preg_match('/^[0-9a-f]{64}$/', $expectedSha) && ! hash_equals($expectedSha, $sha)) {
                self::retryLater($message, 'sha256_mismatch');

                return;
            }

            $contentRefusal = self::inspectFile($tmp, $mime);
            if ($contentRefusal !== null) {
                self::finishRefused($message, $contentRefusal, $mime);

                return;
            }

            self::storeDownloaded($message, $tmp, $mime, $written, $sha);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Grava o ficheiro e a linha — ou nada, se o titular retirou o
     * consentimento entretanto.
     *
     * Mesmo bloqueio que writeUnlessRgpdWithdrawn: a linha do processo é
     * bloqueada e a etapa relida. Ou a retirada já aconteceu e este ficheiro não
     * chega a existir, ou acontece depois e a varredura dela apanha-o.
     */
    private static function storeDownloaded(WhatsAppMessage $message, string $tmp, string $mime, int $size, string $sha): void
    {
        $ext = self::extensionFor($mime);
        $path = self::DIRECTORY . '/' . (int) $message->proposal_id . '/' . Str::uuid() . '.' . $ext;
        $disk = Storage::disk(DocumentStorageService::DISK);

        $written = false;
        try {
            $stored = DB::transaction(function () use ($message, $tmp, $mime, $size, $sha, $path, $disk, &$written) {
                $stage = Proposal::whereKey($message->proposal_id)->lockForUpdate()->value('stage');
                $fresh = WhatsAppMessage::allSectors()->whereKey($message->id)->lockForUpdate()->first();

                if ($stage === null || $stage === 'Recusado RGPD' || ! $fresh || $fresh->media_status !== self::STATUS_PENDING) {
                    return false;
                }

                $in = fopen($tmp, 'rb');
                try {
                    if (! $disk->writeStream($path, $in)) {
                        throw new \RuntimeException('writeStream falhou');
                    }
                    $written = true;
                } finally {
                    if (is_resource($in)) {
                        fclose($in);
                    }
                }
                @chmod($disk->path($path), 0600);
                self::giveToDiskOwner($path);

                $fresh->update([
                    'media_status'          => self::STATUS_STORED,
                    'media_path'            => $path,
                    'media_mime'            => $mime,
                    'media_size'            => $size,
                    'media_sha256'          => $sha,
                    'media_next_attempt_at' => null,
                    'media_error'           => null,
                    // O marcador «a descarregar» sai; fica a legenda do cliente, se
                    // a escreveu (o que ele escreveu, tal e qual).
                    'body'                  => self::captionOf($fresh),
                ]);

                return true;
            });
        } catch (\Throwable $e) {
            // A transação voltou atrás mas o ficheiro já estava escrito: sem
            // linha que aponte para ele, sai já (a tentativa seguinte escreve
            // outro uuid).
            if ($written) {
                $disk->delete($path);
            }
            throw $e;
        }

        if (! $stored) {
            Log::info('WhatsApp media: descarga descartada (processo com consentimento retirado ou linha já tratada)', [
                'message_id' => $message->id,
            ]);
        }
    }

    /**
     * A legenda do cliente, guardada no body entre o marcador e a descarga.
     * O marcador de «a descarregar» é nosso e não é legenda.
     */
    private static function captionOf(WhatsAppMessage $message): ?string
    {
        $body = (string) $message->body;
        $prefix = self::pendingNotice((string) $message->media_type);
        if (str_starts_with($body, $prefix)) {
            $caption = trim(substr($body, strlen($prefix)));

            return $caption === '' ? null : $caption;
        }

        return $body === '' ? null : $body;
    }

    /**
     * O dono do disco privado passa a ser o dono do ficheiro e das pastas.
     *
     * As repetições correm no contentor do scheduler, que corre como root,
     * enquanto o Apache serve como www-data; o disco é privado (0600/0700).
     * Um ficheiro — ou pior, a pasta whatsapp/ ou whatsapp/{processo} — criado
     * por root ficava ilegível para a app (404 na conversa) e impossível de
     * apagar na retirada de consentimento. O entrypoint só acerta os donos no
     * arranque (chown -R), por isso acerta-se aqui, no momento em que se cria.
     * Não faz nada quando não se é root.
     */
    public static function giveToDiskOwner(string $path): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }

        $disk = Storage::disk(DocumentStorageService::DISK);
        $root = rtrim($disk->path(''), '/');
        $uid = @fileowner($root);
        $gid = @filegroup($root);
        if ($uid === false || $gid === false || $uid === 0) {
            return;
        }

        $targets = [$disk->path($path)];
        $dir = dirname($path);
        while ($dir !== '.' && $dir !== '' && $dir !== '/') {
            $targets[] = $disk->path($dir);
            $dir = dirname($dir);
        }
        foreach ($targets as $target) {
            @chown($target, $uid);
            @chgrp($target, $gid);
        }
    }

    /** Lê o corpo para $path; null quando passa de $limit bytes. */
    private static function streamToFile($body, string $path, int $limit): ?int
    {
        $out = fopen($path, 'wb');
        $written = 0;
        try {
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                if ($chunk === '') {
                    continue;
                }
                $written += strlen($chunk);
                if ($written > $limit) {
                    return null;
                }
                fwrite($out, $chunk);
            }
        } finally {
            fclose($out);
        }

        return $written;
    }

    private static function isMetaMediaUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! $parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }
        $host = '.' . strtolower($parts['host']);
        foreach (self::MEDIA_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 429 e 5xx repetem, e também 401/403: um token expirado ou trocado é uma
     * falha de configuração que alguém corrige, e o ficheiro continua na Meta
     * cerca de 30 dias. Os outros 4xx (id inexistente ou expirado) não.
     */
    private static function afterHttpFailure(WhatsAppMessage $message, int $status): void
    {
        if ($status === 401 || $status === 403) {
            self::retryAfterAuthFailure($message, 'http_' . $status);

            return;
        }

        if ($status === 429 || $status >= 500) {
            self::retryLater($message, 'http_' . $status);

            return;
        }

        self::finishFailed($message, 'http_' . $status);
    }

    /**
     * Token recusado: não gasta tentativas. Cinco tentativas davam cerca de 2 h
     * e meia — um token que expira numa sexta à noite perdia todos os ficheiros
     * do fim de semana, que a Meta guarda 30 dias. Tenta de hora a hora até
     * AUTH_RETRY_DAYS depois de a mensagem chegar; só então desiste.
     */
    private static function retryAfterAuthFailure(WhatsAppMessage $message, string $code): void
    {
        $message->refresh();
        if ($message->media_status !== self::STATUS_PENDING) {
            return;
        }

        if ($message->created_at && $message->created_at->lt(now()->subDays(self::AUTH_RETRY_DAYS))) {
            self::finishFailed($message, $code);

            return;
        }

        WhatsAppMessage::allSectors()->whereKey($message->id)
            ->where('media_status', self::STATUS_PENDING)
            ->update([
                'media_attempts'        => max(0, (int) $message->media_attempts - 1),
                'media_next_attempt_at' => now()->addMinutes(60),
                'media_error'           => $code,
                'updated_at'            => now(),
            ]);
    }

    private static function retryLater(WhatsAppMessage $message, string $code): void
    {
        $message->refresh();
        if ($message->media_status !== self::STATUS_PENDING) {
            return;
        }

        $attempts = (int) $message->media_attempts;
        if ($attempts >= self::MAX_ATTEMPTS) {
            self::finishFailed($message, $code);

            return;
        }

        $minutes = self::BACKOFF_MINUTES[max(1, min($attempts, count(self::BACKOFF_MINUTES))) - 1];
        $message->update([
            'media_next_attempt_at' => now()->addMinutes($minutes),
            'media_error'           => substr($code, 0, 64),
        ]);
    }

    /** Desistir: o marcador de hoje volta a ser o texto da mensagem. */
    private static function finishFailed(WhatsAppMessage $message, string $code): void
    {
        $caption = self::captionOf($message);
        WhatsAppMessage::allSectors()->whereKey($message->id)
            ->where('media_status', self::STATUS_PENDING)
            ->update([
                'media_status'          => self::STATUS_FAILED,
                'media_next_attempt_at' => null,
                'media_error'           => substr($code, 0, 64),
                'body'                  => self::withCaption(self::failedNotice((string) $message->media_type), $caption),
                'updated_at'            => now(),
            ]);
        Log::warning('WhatsApp media: descarga abandonada', ['message_id' => $message->id, 'code' => $code]);
    }

    private static function finishRefused(WhatsAppMessage $message, string $reason, string $mime): void
    {
        $caption = self::captionOf($message);
        WhatsAppMessage::allSectors()->whereKey($message->id)
            ->where('media_status', self::STATUS_PENDING)
            ->update([
                'media_status'          => self::STATUS_REFUSED,
                'media_next_attempt_at' => null,
                'media_error'           => $reason,
                'media_mime'            => substr($mime, 0, 100) ?: null,
                'body'                  => self::withCaption(self::refusedNotice((string) $message->media_type, $reason), $caption),
                'updated_at'            => now(),
            ]);
        Log::info('WhatsApp media: ficheiro recusado', ['message_id' => $message->id, 'reason' => $reason]);
    }

    public static function withCaption(string $notice, ?string $caption): string
    {
        return $caption ? $notice . "\n\n" . $caption : $notice;
    }

    // ------------------------------------------------------------------
    // Textos da conversa
    // ------------------------------------------------------------------

    public static function kindLabel(?string $type): string
    {
        return match ($type) {
            'image'    => 'uma imagem',
            'document' => 'um documento',
            'audio', 'voice' => 'uma mensagem de voz',
            'video'    => 'um vídeo',
            'sticker'  => 'um autocolante',
            'location' => 'uma localização',
            'contacts' => 'um contacto',
            default    => 'um anexo',
        };
    }

    /** Enquanto a descarga não termina. A legenda do cliente, se houver, vem a seguir. */
    public static function pendingNotice(string $type): string
    {
        return '[O cliente enviou ' . self::kindLabel($type) . ' por WhatsApp. A guardar o ficheiro na plataforma…]';
    }

    /**
     * O marcador de sempre (WhatsAppWebhookController::mediaPlaceholder), agora
     * reservado ao que não conseguimos guardar.
     */
    public static function failedNotice(string $type): string
    {
        return '[O cliente enviou ' . self::kindLabel($type) . ' por WhatsApp. O ficheiro não foi guardado na plataforma — '
            . 'pede-lhe o envio pela página de documentos do processo.]';
    }

    public static function refusedNotice(string $type, string $reason): string
    {
        $why = self::REFUSAL_REASONS[$reason] ?? 'o ficheiro não é aceite';

        return '[O cliente enviou ' . self::kindLabel($type) . ' por WhatsApp, mas o ficheiro foi recusado: ' . $why . '. '
            . 'Pede-lhe o envio pela página de documentos do processo.]';
    }

    // ------------------------------------------------------------------
    // Verificações (públicas para os testes e para o envio)
    // ------------------------------------------------------------------

    /**
     * Tipo, tamanho declarado e extensão, antes de descarregar um byte.
     * Devolve o código da recusa ou null.
     */
    public static function refusalForDeclared(string $type, string $mime, ?string $filename, ?int $declaredSize): ?string
    {
        $allowed = self::ALLOWED[$type] ?? null;
        if ($allowed === null || ! isset($allowed[$mime])) {
            return 'type_not_allowed';
        }

        if ($declaredSize !== null && $declaredSize > self::MAX_BYTES[$type]) {
            return 'too_large';
        }

        // Sem extensão («Documento digitalizado», o nome que muitos scanners
        // de telemóvel dão) não há nada a contradizer o tipo: decidem o tipo
        // declarado e a assinatura do conteúdo. Uma extensão que existe tem de
        // ser a do tipo.
        if ($filename !== null && $filename !== '') {
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if ($ext !== '' && ! in_array($ext, $allowed[$mime], true)) {
                return 'extension_mismatch';
            }
        }

        return null;
    }

    /** A extensão com que guardamos um ficheiro deste tipo. */
    public static function extensionFor(string $mime): string
    {
        foreach (self::ALLOWED as $byMime) {
            if (isset($byMime[$mime])) {
                return $byMime[$mime][0];
            }
        }

        return 'bin';
    }

    /**
     * O conteúdo tem de ser o que o tipo diz que é (assinatura no início do
     * ficheiro) e não pode ser um executável nem um script. Devolve o código da
     * recusa ou null.
     */
    public static function inspectFile(string $path, string $mime): ?string
    {
        $fh = fopen($path, 'rb');
        $head = $fh ? (string) fread($fh, 8192) : '';
        if ($fh) {
            fclose($fh);
        }

        if ($head === '') {
            return 'empty';
        }

        if (self::looksExecutable($head, $mime)) {
            return 'executable';
        }

        if (! self::signatureMatches($mime, $head)) {
            return 'content_mismatch';
        }

        if (self::containsMacros($path, $mime)) {
            return 'macro';
        }

        return null;
    }

    private static function looksExecutable(string $head, string $mime): bool
    {
        foreach (["MZ", "\x7FELF", "\xCA\xFE\xBA\xBE", "\xFE\xED\xFA\xCE", "\xFE\xED\xFA\xCF", "\xCE\xFA\xED\xFE", "\xCF\xFA\xED\xFE"] as $magic) {
            if (str_starts_with($head, $magic)) {
                return true;
            }
        }

        // «#!» é um script de shell — salvo o cabeçalho de um áudio AMR, que
        // começa por «#!AMR».
        if (str_starts_with($head, '#!') && ! ($mime === 'audio/amr' && str_starts_with($head, "#!AMR"))) {
            return true;
        }

        if ($mime === 'text/plain') {
            $lower = strtolower(ltrim($head, "\xEF\xBB\xBF \t\r\n"));
            if (str_starts_with($lower, '<') || str_contains($lower, '<?php') || str_contains($lower, '<script')) {
                return true;
            }
        }

        return false;
    }

    private static function signatureMatches(string $mime, string $head): bool
    {
        return match ($mime) {
            'image/jpeg'      => str_starts_with($head, "\xFF\xD8\xFF"),
            'image/png'       => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            'application/pdf' => str_starts_with($head, '%PDF-'),
            'text/plain'      => ! str_contains($head, "\0"),
            'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint'
                => str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation'
                => str_starts_with($head, "PK\x03\x04"),
            'audio/ogg'       => str_starts_with($head, 'OggS'),
            'audio/amr'       => str_starts_with($head, '#!AMR'),
            'audio/aac'       => str_starts_with($head, 'ADIF') || (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xF6) === 0xF0),
            'audio/mpeg'      => str_starts_with($head, 'ID3') || (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0),
            'audio/mp4', 'video/mp4', 'video/3gpp' => substr($head, 4, 4) === 'ftyp',
            default           => false,
        };
    }

    /**
     * Um documento do Office com macros é um programa. Nos formatos novos o
     * projeto VBA é a entrada «vbaProject.bin» do ZIP; nos antigos é a stream
     * «_VBA_PROJECT» (nome em UTF-16LE no diretório OLE). Procura-se no ficheiro
     * inteiro, aos bocados, com sobreposição para não perder um nome cortado.
     */
    private static function containsMacros(string $path, string $mime): bool
    {
        $needle = match ($mime) {
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'vbaProject.bin',
            'application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint'
                => mb_convert_encoding('_VBA_PROJECT', 'UTF-16LE', 'UTF-8'),
            default => null,
        };
        if ($needle === null) {
            return false;
        }

        $fh = fopen($path, 'rb');
        if (! $fh) {
            return true;
        }
        $carry = '';
        try {
            while (! feof($fh)) {
                $chunk = $carry . fread($fh, 1024 * 1024);
                if (stripos($chunk, $needle) !== false) {
                    return true;
                }
                $carry = substr($chunk, -strlen($needle));
            }
        } finally {
            fclose($fh);
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Ficheiro guardado
    // ------------------------------------------------------------------

    /**
     * O caminho de um ficheiro desta mensagem, só se estiver dentro da pasta do
     * processo dela. Um caminho fora dali (escrito por outra coisa, ou com «..»)
     * não é servido nem apagado a partir desta linha.
     */
    public static function safePathFor(WhatsAppMessage $message): ?string
    {
        $path = (string) $message->media_path;
        $prefix = self::DIRECTORY . '/' . (int) $message->proposal_id . '/';
        if ($path === '' || ! $message->proposal_id || ! str_starts_with($path, $prefix)
            || str_contains($path, '..') || str_contains($path, '\\') || str_contains(substr($path, strlen($prefix)), '/')) {
            return null;
        }

        return $path;
    }

    /** O nome com que o ficheiro é mostrado e descarregado. */
    public static function displayName(WhatsAppMessage $message): string
    {
        $name = self::safeDisplayName($message->media_original_name);
        if ($name) {
            // «Documento digitalizado», sem extensão: descarregado assim, o
            // computador não sabe com que o abrir.
            return pathinfo($name, PATHINFO_EXTENSION) === ''
                ? $name . '.' . self::extensionFor((string) $message->media_mime)
                : $name;
        }
        $label = match ($message->media_type) {
            'image'    => 'Imagem',
            'audio'    => 'Mensagem de voz',
            'video'    => 'Vídeo',
            default    => 'Documento',
        };

        return $label . ' WhatsApp ' . ($message->created_at?->format('d-m-Y H\hi') ?? '') . '.'
            . self::extensionFor((string) $message->media_mime);
    }

    /** «850 KB», «1,5 MB» — pt-PT, como o resto da plataforma. */
    public static function sizeLabel(?int $bytes): ?string
    {
        if ($bytes === null) {
            return null;
        }
        if ($bytes < 1024 * 1024) {
            return number_format(max(1, (int) round($bytes / 1024)), 0, ',', ' ') . ' KB';
        }

        return number_format($bytes / (1024 * 1024), 1, ',', ' ') . ' MB';
    }

    /** Pode seguir para os documentos do processo (as regras do upload de documentos). */
    public static function savableAsDocument(WhatsAppMessage $message): bool
    {
        return $message->media_status === self::STATUS_STORED
            && in_array($message->media_mime, self::DOCUMENT_MIMES, true)
            && (int) $message->media_size > 0
            && (int) $message->media_size <= self::DOCUMENT_MAX_BYTES;
    }

    /** O que fica numa linha cujo ficheiro foi apagado (retirada, titular removido). */
    public const PURGED_COLUMNS = [
        'media_status'          => self::STATUS_PURGED,
        'media_path'            => null,
        'media_original_name'   => null,
        'media_sha256'          => null,
        'media_id'              => null,
        'media_error'           => null,
        'media_next_attempt_at' => null,
        // LF-1465 — o que o cliente disse, escrito: sai com a mensagem.
        'transcription_status'  => null,
        'transcription_attempt' => null,
        'transcription_started_at' => null,
        'transcription_error'   => null,
        'transcription'         => null,
        'transcribed_at'        => null,
    ];

    /**
     * Os ficheiros de UM titular (SecondHolderService::remove): ficheiro a
     * ficheiro, porque a pasta do processo tem também os do titular que fica.
     * Um `pending` dele também fecha — a descarga não volta a ir buscá-lo.
     */
    public static function purgeFilesOfHolder(int $holderId): void
    {
        $disk = Storage::disk(DocumentStorageService::DISK);

        WhatsAppMessage::allSectors()->where('account_holder_id', $holderId)
            ->whereNotNull('media_type')
            ->get()
            ->each(function (WhatsAppMessage $m) use ($disk) {
                $path = self::safePathFor($m);
                if ($path !== null && $disk->exists($path) && (! $disk->delete($path) || $disk->exists($path))) {
                    Log::error('Remoção de titular: um ficheiro WhatsApp NÃO saiu do disco', ['message_id' => $m->id]);
                }
            });

        WhatsAppMessage::allSectors()->where('account_holder_id', $holderId)
            ->whereNotNull('media_type')
            ->update(self::PURGED_COLUMNS + ['updated_at' => now()]);
    }

    /**
     * Apaga os ficheiros WhatsApp de um processo (retirada de consentimento):
     * a pasta inteira, para apanhar também um ficheiro que uma descarga tenha
     * escrito sem chegar a gravar a linha.
     */
    public static function purgeFilesFor(int $proposalId): void
    {
        $dir = self::DIRECTORY . '/' . $proposalId;

        try {
            // O disco tem `throw => false`: um apagamento falhado devolve false
            // em vez de lançar (a armadilha do purgeFines, LF-100200), por isso
            // o resultado é verificado e fica em log de erro.
            $disk = Storage::disk(DocumentStorageService::DISK);
            if ($disk->directoryMissing($dir)) {
                return;
            }
            $deleted = $disk->deleteDirectory($dir);
            if (! $deleted || ! $disk->directoryMissing($dir)) {
                Log::error('Expurgo RGPD: os ficheiros WhatsApp NÃO saíram do disco', [
                    'proposal_id' => $proposalId,
                    'directory'   => $dir,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Falha ao expurgar os ficheiros WhatsApp', [
                'proposal_id' => $proposalId,
                'directory'   => $dir,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
