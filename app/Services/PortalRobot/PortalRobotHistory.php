<?php

namespace App\Services\PortalRobot;

use App\Models\AccountHolder;
use App\Models\PortalRobotRun;
use App\Models\PortalRobotSession;
use App\Models\Proposal;
use App\Models\ProposalStatusHistory;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * LF-1628 — the robot's entry and exit in the process history (L&F meeting
 * 05/11; André's Q5 a: `ProposalStatusHistory`, «Ver atualizações de
 * estado»). One row per event, no user (the platform wrote it), the process's
 * current status. The time is written into the text with seconds, so a screen
 * that drops them still shows them.
 *
 * The callers guard each event once per session (`entry_logged_at`,
 * `exit_logged_at`), under the session's row lock.
 *
 * On a credit process that history has no screen of its own any more, so the
 * rows also show in the process timeline («Automáticos», PortalRobotSource,
 * Ricardo 06/11): every description starts with PREFIX, which is how the
 * timeline finds them.
 */
final class PortalRobotHistory
{
    public const PREFIX = 'Robô dos portais: ';

    /** Why a session ended, in words that fit both the team's history and the client's email. */
    public const REASONS = [
        'client_never_connected' => 'a ligação ao portal não chegou a abrir',
        'login_timeout'          => 'o tempo para entrar no portal terminou',
        'idle_timeout'           => 'a sessão terminou por inatividade',
        'client_left'            => 'a página foi fechada antes da entrada no portal',
        'cancelled_by_client'    => 'cancelada pelo cliente',
        'cancelled'              => 'a sessão foi cancelada',
        'collect_timeout'        => 'o portal demorou demasiado a entregar os documentos',
        'robot_error'            => 'não foi possível obter os documentos do portal',
        'result_not_delivered'   => 'os documentos obtidos não chegaram à plataforma',
        'import_failed'          => 'não foi possível arquivar os documentos obtidos',
        'service_unavailable'    => 'o serviço de ligação aos portais não estava disponível',
        'busy'                   => 'o serviço de ligação aos portais estava ocupado',
        'start_failed'           => 'não foi possível abrir o portal',
        'service_stopping'       => 'o serviço de ligação aos portais foi reiniciado',
        'expired'                => 'a sessão expirou',
        'refused'                => 'o processo já não aceita documentos',
    ];

    /** Why a filed run was refused (portal_robot_runs.refusal), for the history and the email. */
    public const REFUSALS = [
        'rgpd_withdrawn'         => 'o consentimento RGPD foi retirado, recusado ou expirou',
        'closed'                 => 'o processo está fechado',
        'analysis_closed'        => 'a fase da análise já não aceita documentos',
        'approved'               => 'os documentos da análise já foram aprovados',
        'rgpd_pending'           => 'o consentimento RGPD está por assinar',
        'property_not_requested' => 'os documentos do imóvel ainda não foram pedidos',
        'property_closed'        => 'os documentos do imóvel já não são aceites',
        'identity_mismatch'      => 'a conta do portal não corresponde ao titular',
        'identity_unknown'       => 'não foi possível confirmar que a conta do portal é do titular',
    ];

    public static function reason(?string $code): string
    {
        return self::REASONS[$code] ?? 'a sessão terminou';
    }

    /** dd-mm-YYYY HH:MM:SS on the application's clock (Lisbon), 24 hours. */
    public static function stamp(CarbonInterface $at): string
    {
        return $at->copy()->timezone(config('app.timezone'))->format('d-m-Y H:i:s');
    }

    public static function date(CarbonInterface $at): string
    {
        return $at->copy()->timezone(config('app.timezone'))->format('d-m-Y');
    }

    public static function time(CarbonInterface $at): string
    {
        return $at->copy()->timezone(config('app.timezone'))->format('H:i:s');
    }

    public static function portal(PortalRobotSession $session): string
    {
        return PortalRobotSessionService::PORTAL_LABELS[$session->portal] ?? $session->portal;
    }

    /** The label with its contracted article: «no Portal das Finanças» / «na Segurança Social Direta». */
    private const ARTICLES = ['at' => ['no', 'do', 'ao'], 'ss' => ['na', 'da', 'à']];

    public static function in(PortalRobotSession $session): string
    {
        return (self::ARTICLES[$session->portal][0] ?? 'no') . ' ' . self::portal($session);
    }

    public static function of(PortalRobotSession $session): string
    {
        return (self::ARTICLES[$session->portal][1] ?? 'do') . ' ' . self::portal($session);
    }

    public static function to(PortalRobotSession $session): string
    {
        return (self::ARTICLES[$session->portal][2] ?? 'ao') . ' ' . self::portal($session);
    }

    /** E1 — the client got in and the robot started working inside the portal. */
    public static function entry(PortalRobotSession $session, CarbonInterface $at): void
    {
        self::write($session, self::PREFIX . 'entrou ' . self::in($session) . self::who($session) . ' às ' . self::stamp($at) . '.');
    }

    /**
     * E1 when the service's `authenticated` callback never reached the platform
     * but the robot evidently got in (a result came, or `closed` says so). The
     * time is not known here and is never made up.
     */
    public static function entryUnrecorded(PortalRobotSession $session): void
    {
        self::write($session, self::PREFIX . 'entrou ' . self::in($session) . self::who($session) . '; hora de entrada não registada pela plataforma.');
    }

    /** The robot was inside the portal: its entry was recorded, with or without the time. */
    public static function entered(PortalRobotSession $session): bool
    {
        return $session->authenticated_at !== null || $session->entry_logged_at !== null;
    }

    private static function who(PortalRobotSession $session): string
    {
        $holder = AccountHolder::find($session->account_holder_id);

        return $holder && trim((string) $holder->name) !== '' ? ' (titular ' . trim($holder->name) . ')' : '';
    }

    /**
     * E2 / E3 — the stream service destroyed the session browser. E2 when the
     * robot had entered; E3 when it never did. The portal-session line follows
     * the service's logout report: never «terminada: sim» without «ok».
     */
    public static function exit(PortalRobotSession $session, CarbonInterface $at): void
    {
        $logout = match ($session->logout_status) {
            'ok' => 'sessão no portal terminada: sim',
            'failed' => 'sessão no portal terminada: não confirmada',
            default => null,
        };
        if (self::entered($session)) {
            [$obtained, $total] = self::counts($session);
            self::write($session, self::PREFIX . 'saiu ' . self::of($session) . ' às ' . self::stamp($at)
                . ' — ' . ($logout ?? 'sessão no portal terminada: não confirmada')
                . "; documentos obtidos: {$obtained} de {$total}.");

            return;
        }
        self::write($session, self::PREFIX . 'ligação ' . self::to($session) . ' terminada às ' . self::stamp($at)
            . ' sem entrada do robô (' . self::reason($session->reason) . ')' . ($logout ? "; {$logout}" : '') . '.');
    }

    /** E3 for a session the service never opened (busy, down, failed to start): history only (André, Q2 a). */
    public static function notOpened(PortalRobotSession $session, CarbonInterface $at): void
    {
        self::write($session, self::PREFIX . 'ligação ' . self::to($session) . ' terminada às ' . self::stamp($at)
            . ' sem entrada do robô (' . self::reason($session->reason) . ').');
    }

    /** E4 — the documents came back but the process refused them. */
    public static function refused(PortalRobotSession $session, string $refusal, CarbonInterface $at): void
    {
        self::write($session, self::PREFIX . 'corrida ' . self::in($session) . ' recusada às ' . self::stamp($at)
            . ': ' . (self::REFUSALS[$refusal] ?? self::REASONS['refused']) . '.');
    }

    /** E5 — the session ended ($at) and the service never reported the exit. */
    public static function unconfirmed(PortalRobotSession $session, CarbonInterface $at): void
    {
        $entered = self::entered($session);
        $what = match (true) {
            $session->reason === 'expired' => self::PREFIX . 'sessão ' . self::in($session) . ' expirada às ' . self::stamp($at) . ' (limite da plataforma)',
            $entered => self::PREFIX . 'sessão ' . self::in($session) . ' terminada às ' . self::stamp($at),
            default => self::PREFIX . 'ligação ' . self::to($session) . ' terminada às ' . self::stamp($at) . ' (' . self::reason($session->reason) . ')',
        };
        $docs = '';
        if ($entered) {
            [$obtained, $total] = self::counts($session);
            $docs = "; documentos obtidos: {$obtained} de {$total}";
        }
        self::write($session, $what . '; saída do robô não confirmada pelo serviço' . $docs . '.');
    }

    /** @return array{0: int, 1: int} documents of this session obtained (filed or already there) / asked for */
    public static function counts(PortalRobotSession $session): array
    {
        $asked = array_values(array_unique((array) $session->documents));
        $run = $session->portal_robot_run_id ? PortalRobotRun::find($session->portal_robot_run_id) : null;
        $got = [];
        foreach ((array) $run?->documents as $row) {
            if (in_array($row['outcome'] ?? null, ['filed', 'duplicate'], true)) {
                $got[$row['doc']] = true;
            }
        }

        return [count(array_intersect($asked, array_keys($got))), count($asked)];
    }

    private static function write(PortalRobotSession $session, string $description): void
    {
        $proposal = Proposal::find($session->proposal_id);
        if (! $proposal || $proposal->proposal_status_id === null) {
            Log::warning('LF-1628: process without a status, robot history row not written', ['session' => $session->uuid]);

            return;
        }
        ProposalStatusHistory::create([
            'proposal_id'        => $proposal->id,
            'proposal_status_id' => $proposal->proposal_status_id,
            'user_id'            => null,
            'description'        => $description,
        ]);
    }
}
