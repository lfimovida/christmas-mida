<?php

namespace App\Services\PortalRobot;

use App\Models\EmailNotificationType;
use App\Models\PortalRobotRun;
use App\Models\PortalRobotSession;
use App\Models\ProposalEmailLog;
use App\Support\MailGuardStore;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * LF-100706 — monitorização do robô dos portais (LF-1560) quando estiver
 * ligado: lê as tabelas das sessões e o /healthz interno do serviço e avisa no
 * Discord lf-alerts (o mesmo canal dos avisos da Real Vida, LF-100261).
 *
 * Plano em /root/Shared/lf-team/robot-monitoring.md (A2-A7 + resumo diário):
 *  - A2 a plataforma não chega ao serviço (2 verificações seguidas);
 *  - A3 sessão cuja saída da conta do portal do cliente não ficou confirmada
 *    (logout falhado, ou fechada pelo sweep depois da entrada) — um aviso por
 *    sessão, porque é a prova do LF-1628 para a validação jurídica (LF-1372);
 *  - A4 ≥ 2 sessões em 15 min que não chegaram a abrir (start_failed,
 *    service_unavailable, busy);
 *  - A5 o mesmo documento com «ecrã inesperado» em ≥ 2 sessões em 24 h: o
 *    portal mudou (ação: LF-100615);
 *  - A6 identidade da conta do portal recusada em ≥ 3 sessões em 24 h;
 *  - A7 emails do robô: falhas e tipos desligados, no resumo diário.
 *
 * Histerese como no RvsOutageAlerter: uma mensagem quando a condição começa,
 * uma quando acaba; o estado vive no store `mail_guard` (sobrevive ao
 * `cache:clear` do arranque). O estado só avança quando o Discord aceitou a
 * mensagem: um envio falhado repete-se na volta seguinte.
 *
 * Calado com a flag desligada ou sem DISCORD_ALERTS_WEBHOOK (dev, stagings).
 * As mensagens não levam dados do cliente: só ids internos (processo, início
 * do uuid da sessão), portal, códigos e contagens.
 */
final class PortalRobotMonitor
{
    private const PREFIX = 'portal_robot_monitor:';

    private const STATE_TTL = 14 * 86400;

    /** A2: falhas seguidas do /healthz antes do aviso (verificação a cada 5 min). */
    public const HEALTH_MISSES = 2;

    public const NO_START = ['start_failed', 'service_unavailable', 'busy'];

    public const IDENTITY = ['identity_mismatch', 'identity_unknown'];

    /** @var array<int, string> mensagens desta volta (o comando mostra-as) */
    private array $sent = [];

    public function __construct(private readonly bool $dryRun = false)
    {
    }

    public static function active(): bool
    {
        return PortalRobotImportService::enabled() && self::webhook() !== '';
    }

    /** @return array<int, string> as mensagens enviadas (ou, em dry-run, que seriam) */
    public function run(): array
    {
        $this->health();
        $this->unconfirmedExits();
        $this->windowed('no_start', $this->noStart(), ':red_circle: **Robô dos portais: sessões que não abrem**', ':green_circle: **Robô dos portais: sem novas falhas de arranque nos últimos 15 min**');
        $this->portalChanges();
        $this->windowed('identity', $this->identityRefusals(), ':orange_circle: **Robô dos portais: identidade recusada várias vezes**', ':green_circle: **Robô dos portais: identidade sem recusas repetidas**');

        return $this->sent;
    }

    // -- A2 -------------------------------------------------------------------

    private function health(): void
    {
        $problem = $this->probe();
        $key = 'health';
        $state = $this->get($key) ?? ['misses' => 0, 'posted' => false];

        if ($problem === null) {
            if ($state['posted'] && ! $this->post(":green_circle: **Robô dos portais: serviço outra vez acessível** · " . app()->environment() . "\nEsteve inacessível desde as " . self::hm($state['since']) . '.')) {
                return;
            }
            $this->forget($key);

            return;
        }

        $state['misses']++;
        $state['since'] ??= now()->getTimestamp();
        $state['problem'] = $problem;
        if (($state['misses'] >= self::HEALTH_MISSES || $this->dryRun) && ! $state['posted']) {
            $state['posted'] = $this->post(sprintf(
                ":red_circle: **Robô dos portais: a plataforma não chega ao serviço** · %s\n%s (desde as %s). Os clientes veem «O serviço de ligação aos portais não está disponível».",
                app()->environment(),
                $problem,
                self::hm($state['since']),
            ));
        }
        $this->put($key, $state);
    }

    /** null = saudável; senão a razão, sem URL nem segredo. */
    private function probe(): ?string
    {
        if (! PortalRobotSessionService::available()) {
            return 'configuração incompleta (PORTAL_ROBOT_STREAM_URL / _PUBLIC_URL / _SECRET)';
        }
        try {
            $response = Http::timeout(5)->connectTimeout(3)->acceptJson()
                ->get(rtrim((string) config('portal_robot.stream.url'), '/') . '/healthz');
            if (! $response->successful()) {
                return "/healthz respondeu HTTP {$response->status()}";
            }

            return $response->json('ok') === true ? null : '/healthz sem "ok": true';
        } catch (\Throwable $e) {
            return '/healthz sem resposta (' . class_basename($e) . ')';
        }
    }

    // -- A3 -------------------------------------------------------------------

    /** Uma mensagem por sessão nova (últimos 7 dias); as já avisadas ficam no estado. */
    private function unconfirmedExits(): void
    {
        $key = 'exits';
        $seen = $this->get($key) ?? [];
        $since = now()->subDays(7);
        $seen = array_filter($seen, fn ($t) => $t >= $since->getTimestamp());

        $rows = self::unconfirmed()
            ->where('created_at', '>=', $since)
            ->orderBy('id')
            ->get(['id', 'uuid', 'proposal_id', 'portal', 'logout_status', 'exit_logged_at']);
        $new = $rows->reject(fn ($s) => isset($seen[$s->uuid]));
        if ($new->isEmpty()) {
            $this->put($key, $seen);

            return;
        }

        $lines = $new->take(10)->map(fn ($s) => sprintf(
            '· sessão %s · processo #%d · %s · %s · %s',
            substr($s->uuid, 0, 8),
            $s->proposal_id,
            strtoupper($s->portal),
            match ($s->logout_status) {
                'failed' => 'logout falhou',
                'none'   => 'o serviço não encontrou sessão a terminar depois da entrada',
                default  => 'saída não confirmada pelo serviço',
            },
            $s->exit_logged_at->clone()->setTimezone('Europe/Lisbon')->format('d-m H:i'),
        ))->implode("\n");
        $more = $new->count() > 10 ? "\n… e mais " . ($new->count() - 10) : '';

        if ($this->post(sprintf(
            ":rotating_light: **Robô dos portais: saída da conta do portal não confirmada** · %s\n%s%s\nVer o log do portal-stream (`logout` / `logout_failed`) destas sessões; o André decide se o cliente tem de ser avisado.",
            app()->environment(),
            $lines,
            $more,
        ))) {
            foreach ($new as $s) {
                $seen[$s->uuid] = now()->getTimestamp();
            }
        }
        $this->put($key, $seen);
    }

    // -- A4 / A6 (condições com janela) ---------------------------------------

    /** @return array{0: bool, 1: string} ativa?, detalhe */
    private function noStart(): array
    {
        $rows = PortalRobotSession::query()
            ->where('status', 'failed')
            ->whereIn('reason', self::NO_START)
            ->where('finished_at', '>=', now()->subMinutes(15))
            ->get(['reason']);

        return [$rows->count() >= 2, sprintf('%d nos últimos 15 min (%s).', $rows->count(), self::tally($rows->pluck('reason')->all()))];
    }

    /** @return array{0: bool, 1: string} */
    private function identityRefusals(): array
    {
        $n = $this->sessionRuns()->filter(function (PortalRobotRun $run) {
            if (in_array($run->refusal, self::IDENTITY, true)) {
                return true;
            }

            return collect((array) $run->documents)->contains(fn ($r) => in_array($r['outcome'] ?? null, self::IDENTITY, true));
        })->count();

        return [$n >= 3, "{$n} sessões nas últimas 24 h: o cliente entrou com a conta de outra pessoa, ou a leitura do NIF no portal deixou de funcionar."];
    }

    private function windowed(string $key, array $check, string $startTitle, string $endTitle): void
    {
        [$on, $detail] = $check;
        $state = $this->get($key);

        if ($on && $state === null) {
            if ($this->post($startTitle . ' · ' . app()->environment() . "\n" . $detail)) {
                $this->put($key, ['since' => now()->getTimestamp()]);
            }
        } elseif (! $on && $state !== null) {
            if ($this->post($endTitle . ' · ' . app()->environment() . "\nDesde as " . self::hm($state['since']) . '.')) {
                $this->forget($key);
            }
        }
    }

    // -- A5 -------------------------------------------------------------------

    /** Por documento: «ecrã inesperado» em ≥ 2 sessões distintas nas últimas 24 h. */
    private function portalChanges(): void
    {
        $byDoc = [];
        foreach ($this->sessionRuns() as $run) {
            foreach ((array) $run->documents as $r) {
                if (($r['robot_status'] ?? null) === 'unexpected_screen' && is_string($r['doc'] ?? null)) {
                    $byDoc[$r['doc']][$run->id] = true;
                }
            }
        }

        $state = $this->get('portal_changes') ?? [];
        $flagged = array_keys(array_filter($byDoc, fn ($runs) => count($runs) >= 2));
        foreach ($flagged as $doc) {
            if (! isset($state[$doc]) && $this->post(sprintf(
                ":orange_circle: **Robô dos portais: o portal pode ter mudado** · %s · %s\nEcrã inesperado em %d sessões nas últimas 24 h. Os clientes carregam esse documento à mão; corrigir o robô (LF-100615) ou desligar só este documento.",
                app()->environment(),
                $doc,
                count($byDoc[$doc]),
            ))) {
                $state[$doc] = now()->getTimestamp();
            }
        }
        foreach (array_diff(array_keys($state), $flagged) as $doc) {
            if ($this->post(":green_circle: **Robô dos portais: sem ecrãs inesperados** · " . app()->environment() . " · {$doc}\nNenhuma repetição nas últimas 24 h.")) {
                unset($state[$doc]);
            }
        }
        $state === [] ? $this->forget('portal_changes') : $this->put('portal_changes', $state);
    }

    // -- Resumo diário (A7 incluído) ------------------------------------------

    public function digest(): array
    {
        $from = now()->subDay();
        $sessions = PortalRobotSession::query()->where('created_at', '>=', $from)->get(['portal', 'status', 'reason']);

        $lines = [];
        foreach (PortalRobotSessionService::PORTALS as $portal) {
            $mine = $sessions->where('portal', $portal);
            $lines[] = sprintf('· %s: %d sessões%s', strtoupper($portal), $mine->count(), $mine->isEmpty() ? '' : ' (' . self::tally($mine->pluck('status')->all()) . ')');
        }

        $docs = [];
        foreach ($this->sessionRuns() as $run) {
            foreach ((array) $run->documents as $r) {
                $doc = is_string($r['doc'] ?? null) ? $r['doc'] : '?';
                $ok = in_array($r['outcome'] ?? null, ['filed', 'duplicate'], true);
                $docs[$doc][$ok ? 'ok' : 'falhou'] = ($docs[$doc][$ok ? 'ok' : 'falhou'] ?? 0) + 1;
            }
        }
        ksort($docs);
        $docLine = $docs === [] ? '· documentos: nenhum' : '· documentos: ' . collect($docs)
            ->map(fn ($c, $doc) => sprintf('%s %d ok / %d falhou', $doc, $c['ok'] ?? 0, $c['falhou'] ?? 0))->implode('; ');

        $reasons = $sessions->pluck('reason')->filter()->all();
        $unconfirmed = self::unconfirmed()->where('exit_logged_at', '>=', $from)->count();
        // client_notified_at marca a tentativa (é posto antes do envio): «tentados», não «entregues»
        $notified = PortalRobotSession::query()->where('client_notified_at', '>=', $from)->count();
        $mailFailed = ProposalEmailLog::query()->where('email_type_key', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE)
            ->where('sent_at', '>=', $from)->get(['context'])
            ->filter(fn ($l) => str_starts_with((string) ($l->context['attempted_type_key'] ?? ''), 'funding_portal_documents'))->count();
        $off = collect(['funding_portal_documents_client', 'funding_portal_documents_obtained'])
            ->reject(fn ($key) => (bool) EmailNotificationType::where('key', $key)->where('is_active', true)->first()?->setting?->is_enabled)
            ->values()->all();

        $text = sprintf(
            ":bar_chart: **Robô dos portais: resumo das últimas 24 h** · %s\n%s\n%s\n· razões: %s\n· saídas não confirmadas / logout falhado: %d\n· emails de fecho ao cliente: %d tentados, %d falhados%s",
            app()->environment(),
            implode("\n", $lines),
            $docLine,
            $reasons === [] ? 'nenhuma' : self::tally($reasons, 5),
            $unconfirmed,
            $notified,
            $mailFailed,
            $off === [] ? '' : "\n:warning: tipos de email desligados em Definições de Email: " . implode(', ', $off),
        );
        $this->post($text);

        return $this->sent;
    }

    // -- apoio ----------------------------------------------------------------

    /**
     * A3: logout falhado; ou, depois da entrada, fechada sem o serviço confirmar
     * a saída (sweep, logout null) ou com o serviço a dizer que não havia sessão
     * a terminar (`none`, o que closureData() também lê como não fechada). A
     * entrada conta por `authenticated_at` OU `entry_logged_at`: com o callback
     * `authenticated` perdido, result() regista só a entrada no histórico.
     */
    private static function unconfirmed()
    {
        return PortalRobotSession::query()
            ->whereNotNull('exit_logged_at')
            ->where(function ($q) {
                $q->where('logout_status', 'failed')
                    ->orWhere(fn ($q) => $q
                        ->where(fn ($q) => $q->whereNull('logout_status')->orWhere('logout_status', 'none'))
                        ->where(fn ($q) => $q->whereNotNull('authenticated_at')->orWhereNotNull('entry_logged_at')));
            });
    }

    /** Os resultados das sessões (não os do artisan) das últimas 24 h. */
    private function sessionRuns()
    {
        return PortalRobotRun::query()->where('source', 'session')->where('created_at', '>=', now()->subDay())
            ->get(['id', 'refusal', 'documents']);
    }

    private static function tally(array $values, ?int $top = null): string
    {
        $counts = array_count_values(array_map('strval', $values));
        arsort($counts);
        if ($top !== null) {
            $counts = array_slice($counts, 0, $top, true);
        }

        return collect($counts)->map(fn ($n, $v) => "{$v} {$n}")->implode(', ');
    }

    private function post(string $content): bool
    {
        $content = mb_substr($content, 0, 1900);
        if ($this->dryRun) {
            $this->sent[] = $content;

            return true;
        }
        try {
            Http::timeout(5)->connectTimeout(3)->post(self::webhook(), ['content' => $content])->throw();
            $this->sent[] = $content;

            return true;
        } catch (\Throwable $e) {
            // o URL do webhook nunca vai para o log
            Log::warning('LF-100706: aviso do robô dos portais não enviado ao Discord', ['exception' => get_class($e)]);

            return false;
        }
    }

    private function get(string $key): ?array
    {
        return $this->dryRun ? null : MailGuardStore::cache()->get(self::PREFIX . $key);
    }

    private function put(string $key, array $value): void
    {
        if (! $this->dryRun) {
            MailGuardStore::cache()->put(self::PREFIX . $key, $value, self::STATE_TTL);
        }
    }

    private function forget(string $key): void
    {
        if (! $this->dryRun) {
            MailGuardStore::cache()->forget(self::PREFIX . $key);
        }
    }

    private static function hm(int $ts): string
    {
        return Carbon::createFromTimestamp($ts, 'Europe/Lisbon')->format('H:i');
    }

    private static function webhook(): string
    {
        return trim((string) config('services.rvs_alerts.discord_webhook'));
    }
}
