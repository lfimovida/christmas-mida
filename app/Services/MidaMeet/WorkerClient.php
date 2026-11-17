<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * LF-100512 — a plataforma a falar com o worker Node das reuniões da Mida.
 *
 * Contrato (card LF-100512, «## Decisions»), JSON com bearer partilhado
 * MIDA_MEET_WORKER_TOKEN:
 *   POST /api/meetings                       → {bot_id, avatar_url}
 *   POST /api/meetings/{uuid}/actions        → {ok}
 *   GET  /api/meetings/{uuid}                → estado atual
 *   GET  /api/meetings/{uuid}/artifacts/{k}  → ficheiro (stream)
 *
 * Sem URL configurado nada sai daqui (configured() = false) e o painel diz
 * «worker não configurado». Erros de rede ou HTTP ≥ 400 viram
 * WorkerUnavailable, com uma mensagem que se pode mostrar (nunca o token).
 */
class WorkerClient
{
    public const ACTIONS = ['mute', 'unmute', 'suggestions_on', 'suggestions_off', 'leave', 'say', 'simulate', 'retry_minutes', 'start_capture', 'stop_capture'];

    public function configured(): bool
    {
        return $this->baseUrl() !== '' && trim((string) config('services.mida_meet.worker_token')) !== '';
    }

    /**
     * Pede ao worker que mande a Mida à reunião. Idempotente no uuid: repetir
     * com o mesmo uuid (e o mesmo token) devolve o mesmo bot.
     *
     * `created` = false quando o worker respondeu 202 (a Recall ainda está a
     * criar o bot, até ~5 min): repetir mais tarde, até 201/200 ou um callback
     * de estado `failed`.
     *
     * @return array{created: bool, bot_id: ?string, avatar_url: ?string}
     */
    public function createMeeting(MidaMeeting $meeting, string $callbackToken): array
    {
        MeetingInformation::assertReady($meeting);
        $timeout = max(30, (int) config('services.mida_meet.create_timeout', 120));
        $response = $this->send(fn (PendingRequest $http) => $http->timeout($timeout)->post('/api/meetings', [
            'uuid' => $meeting->uuid,
            'generation' => $meeting->generation,
            'title' => $meeting->title,
            'platform' => $meeting->platform,
            'join_url' => $meeting->join_url,
            'variant' => $meeting->variant,
            'language' => 'pt-PT',
            'callback_url' => self::callbackUrl($meeting),
            'callback_token' => $callbackToken,
            'options' => [
                'proactive_chat' => (bool) $meeting->suggestions_enabled,
                'mute' => (bool) $meeting->muted,
            ],
            'capture_mode' => 'controlled',
        ]), [409, 503]);

        if (in_array($response->status(), [409, 503], true)) {
            if ($response->json('error_code') !== 'creation_unknown') {
                throw new WorkerUnavailable('A criação no worker não foi confirmada.', $response->status());
            }

            return ['created' => false, 'bot_id' => null, 'avatar_url' => null, 'reconciliation_required' => true];
        }

        return [
            'created' => $response->status() !== 202,
            'bot_id' => is_string($response->json('bot_id')) ? $response->json('bot_id') : null,
            'avatar_url' => is_string($response->json('avatar_url')) ? $response->json('avatar_url') : null,
        ];
    }

    /**
     * Diz ao worker que a plataforma já tem a sua cópia (gravação, transcrição,
     * ata): o worker liberta os ficheiros da reunião. 404 = já não os tinha.
     */
    public function release(MidaMeeting $meeting): void
    {
        $this->assertConfigured();

        try {
            $response = $this->http()->delete('/api/meetings/'.rawurlencode($meeting->uuid), ['generation' => $meeting->generation]);
        } catch (\Throwable $e) {
            throw new WorkerUnavailable('O worker das reuniões não respondeu.', 0, $e);
        }

        if (! $response->successful()) {
            throw new WorkerUnavailable("O worker das reuniões recusou libertar a reunião (HTTP {$response->status()}).", $response->status());
        }
    }

    public function action(MidaMeeting $meeting, string $action, ?string $text = null, ?string $requestId = null): array
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new \InvalidArgumentException("Ação desconhecida: {$action}");
        }
        if ($action === 'start_capture') {
            MeetingInformation::assertReady($meeting);
        }

        $payload = ['action' => $action, 'generation' => $meeting->generation];
        if ($text !== null && ! in_array($action, ['start_capture', 'stop_capture'], true)) {
            $payload['text'] = $text;
        }
        if ($requestId !== null) {
            $payload['request_id'] = $requestId;
        }

        $response = $this->send(fn (PendingRequest $http) => $http->post(
            '/api/meetings/'.rawurlencode($meeting->uuid).'/actions',
            $payload
        ));

        return (array) $response->json();
    }

    public function state(MidaMeeting $meeting): array
    {
        $state = (array) $this->send(fn (PendingRequest $http) => $http->get(
            '/api/meetings/'.rawurlencode($meeting->uuid), ['generation' => $meeting->generation]
        ))->json();
        if (($state['generation'] ?? null) !== $meeting->generation) {
            throw new WorkerUnavailable('O worker respondeu com uma geração diferente.', 409);
        }

        return $state;
    }

    /**
     * O ficheiro de um artefacto, em stream. Devolve null quando o worker diz
     * 404 (ainda não existe — a transcrição da Recall chega minutos depois).
     */
    public function artifact(MidaMeeting $meeting, string $kind): ?Response
    {
        if (! in_array($kind, MidaMeeting::ARTIFACTS, true)) {
            throw new \InvalidArgumentException("Artefacto desconhecido: {$kind}");
        }

        $this->assertConfigured();

        try {
            $response = $this->http()
                // Uma gravação de 1h30 leva minutos a passar: o timeout do
                // pedido normal (15 s) cortava-a a meio.
                ->timeout(max(900, $this->timeout()))
                ->withOptions(['stream' => true, 'allow_redirects' => false])
                ->get('/api/meetings/'.rawurlencode($meeting->uuid).'/artifacts/'.$kind, ['generation' => $meeting->generation]);
        } catch (\Throwable $e) {
            throw new WorkerUnavailable('O worker das reuniões não respondeu.', 0, $e);
        }

        if ($response->status() === 404) {
            return null;
        }
        if (! $response->successful()) {
            throw new WorkerUnavailable("O worker das reuniões recusou o pedido (HTTP {$response->status()}).", $response->status());
        }

        return $response;
    }

    /** O URL BASE dos callbacks: o worker acrescenta /events, /state e /minutes. */
    public static function callbackUrl(MidaMeeting $meeting): string
    {
        $origin = trim((string) config('services.mida_meet.callback_origin', ''));
        if ($origin !== '') {
            $parts = parse_url($origin);
            if (! filter_var($origin, FILTER_VALIDATE_URL) || ! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
                throw new WorkerUnavailable('Origem pública dos callbacks inválida.', 423);
            }

            return rtrim($origin, '/').'/api/mida-meet/'.$meeting->uuid;
        }

        return rtrim(url('/api/mida-meet/'.$meeting->uuid), '/');
    }

    public function manifest(MidaMeeting $meeting): array
    {
        return (array) $this->send(fn (PendingRequest $http) => $http->get(
            '/api/meetings/'.rawurlencode($meeting->uuid).'/manifest', ['generation' => $meeting->generation]
        ))->json();
    }

    public function acknowledge(MidaMeeting $meeting, array $receipts): void
    {
        $this->send(fn (PendingRequest $http) => $http->post(
            '/api/meetings/'.rawurlencode($meeting->uuid).'/ack', [
                'generation' => $meeting->generation,
                'artifacts' => array_intersect_key($receipts, array_flip(MidaMeeting::ARTIFACTS)),
            ]
        ));
    }

    private function send(callable $call, array $allowedStatuses = []): Response
    {
        $this->assertConfigured();

        try {
            /** @var Response $response */
            $response = $call($this->http());
        } catch (\Throwable $e) {
            throw new WorkerUnavailable('O worker das reuniões não respondeu.', 0, $e);
        }

        if (! $response->successful() && ! in_array($response->status(), $allowedStatuses, true)) {
            $detail = $response->json('error');
            throw new WorkerUnavailable(
                'O worker das reuniões recusou o pedido (HTTP '.$response->status().')'
                .(is_string($detail) && $detail !== '' ? ': '.mb_substr($detail, 0, 200) : '').'.',
                $response->status()
            );
        }

        return $response;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withToken((string) config('services.mida_meet.worker_token'))
            ->acceptJson()
            ->asJson()
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(5)
            ->timeout($this->timeout());
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new WorkerUnavailable('Worker não configurado (MIDA_MEET_WORKER_URL).');
        }
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('services.mida_meet.worker_url')), '/');
    }

    private function timeout(): int
    {
        return max(1, (int) config('services.mida_meet.timeout', 15));
    }
}
