<?php

namespace App\Services\Reminders;

use App\Models\PolicyRiskAlert;
use App\Models\RvsSnapshotReceipt;
use App\Models\RvsSync;
use App\Models\User;
use App\Notifications\PolicyPaymentAtRiskNotification;
use App\Support\VisualDesignerAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * LF-100307 — o sininho das cobranças.
 *
 * Depois de cada sincronização RVS avisa o consultor responsável de cada
 * apólice que ENTROU em risco: atraso de pagamento, processo de anulação ou
 * recibo anulado — os mesmos três relatórios que desenham o pop-up da homepage.
 * «Em cobrança» não conta: é o estado normal de um recibo por pagar, e a regra
 * do Francisco (23/09) é que esses clientes não geram contacto.
 *
 * Regras (decisões do André, 23/09):
 *  - UMA notificação por consultor por sincronização, com a lista das apólices
 *    novas. A primeira execução em produção apanha o que já está em risco, e
 *    isso são dezenas de apólices por consultor — uma por apólice seria spam.
 *  - Idempotente: enquanto a apólice continuar num destes relatórios, não volta
 *    a avisar. Só volta a avisar se sair de todos e voltar a entrar. O registo
 *    é a tabela policy_risk_alerts, e não uma diferença antes/depois do
 *    snapshot: com o registo, um aviso que falhe (servidor de email em baixo)
 *    é tentado de novo na sincronização seguinte em vez de se perder.
 *  - Responsável = o dono da apólice na plataforma (policies.user_id, copiado
 *    para owner_user_id em cada linha do snapshot) — o mesmo que decide quem
 *    vê o pop-up. Apólice sem dono (a Real Vida conhece-a, a plataforma não):
 *    ninguém é avisado, e o número de apólices nessa situação fica no log.
 *  - Email e base de dados. O email obedece a EmailNotificationSetting — o
 *    interruptor E os destinatários (LF-100330, ver
 *    PolicyPaymentAtRiskNotification::via/emailRecipients); desligado no
 *    Admin, fica só o sino. Os outros destinatários configurados (papéis,
 *    endereços, superior) recebem uma cópia por email; uma cópia falhada fica
 *    no log e não impede o registo do aviso do dono.
 *  - Fora do caminho crítico (LF-100329): RvsSnapshotSync chama isto DEPOIS
 *    de a resposta sair (terminating), e a notificação está em fila
 *    (ShouldQueue). Cada consultor tem o seu try: uma falha não trava os
 *    outros. O tempo total fica no log («duration_ms»).
 *
 * Não lê nem expõe contactos do cliente: só o nome do tomador que a própria
 * Real Vida escreve no relatório — e esse só a quem a lista «Apólices em
 * Risco» o mostra (LF-100353: PolicyPaymentAtRiskNotification::dataFor).
 */
class AtRiskAlertService
{
    /** Relatórios do snapshot que contam como «em risco», do pior para o menos grave. */
    public const REPORTS = ['cancelled', 'pending_cancellation', 'overdue'];

    /**
     * @return array{notified_users: int, policies: int, unassigned: int, designer_owned?: int, failed_users: int, skipped?: bool, copies?: int, failed_copies?: int, duration_ms?: int}
     */
    public function notifyNewlyAtRisk(?int $syncId = null): array
    {
        // Duas sincronizações quase ao mesmo tempo (a página RVS e o fecho de
        // comissões) liam o mesmo registo antes de qualquer uma o escrever e
        // avisavam os mesmos consultores duas vezes — o insertOrIgnore evita a
        // linha repetida, não a notificação repetida. Com o lock, a segunda
        // não avisa ninguém: o que ela trouxe de novo fica para a próxima
        // sincronização, porque não deixa registo. 15 min cobre o envio
        // síncrono (QUEUE_CONNECTION=sync) de uma rede inteira.
        $started = hrtime(true);
        $lock = Cache::lock('lf-100307:policy-risk-alerts', 900);

        if (! $lock->get()) {
            Log::warning('LF-100307: avisos de apólices em risco adiados — outra sincronização está a avisar', [
                'rvs_sync_id' => $syncId,
            ]);

            return ['notified_users' => 0, 'policies' => 0, 'unassigned' => 0, 'failed_users' => 0, 'skipped' => true];
        }

        try {
            return $this->notifyUnderLock($syncId, $started);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{notified_users: int, policies: int, unassigned: int, designer_owned: int, failed_users: int, copies: int, failed_copies: int, duration_ms: int}
     */
    private function notifyUnderLock(?int $syncId, int $started): array
    {
        $atRisk = $this->atRiskPolicies();

        $this->releaseRecovered($atRisk);

        $already = PolicyRiskAlert::query()
            ->get(['policy_number', 'user_id'])
            ->map(fn ($a) => $a->policy_number . '|' . $a->user_id)
            ->flip();

        $unassigned = $atRisk->whereNull('owner_user_id')->count();

        $new = $atRisk
            ->whereNotNull('owner_user_id')
            ->reject(fn (array $p) => $already->has($p['policy_number'] . '|' . $p['owner_user_id']));

        $notifiedUsers = 0;
        $policies = 0;
        $failedUsers = 0;
        $copies = 0;
        $failedCopies = 0;
        $designerOwned = 0;

        foreach ($new->groupBy('owner_user_id') as $ownerId => $items) {
            $owner = User::find($ownerId);
            if (! $owner) {
                continue;
            }

            // LF-100429 — a Designer 3D (externa, sem acesso às apólices) não
            // recebe dados de clientes: a apólice conta como sem dono. Sem
            // registo, por isso quem a receber na reatribuição é avisado.
            if (VisualDesignerAccess::restricts($owner)) {
                $designerOwned += $items->count();
                continue;
            }

            $items = $items->values();

            $payload = $this->payload($items, $owner);

            try {
                // LF-100353 — o dono vê os seus clientes seja qual for o cargo;
                // passa pela mesma função que a lista, para nunca divergirem.
                $owner->notify(new PolicyPaymentAtRiskNotification(
                    PolicyPaymentAtRiskNotification::dataFor($owner, $payload),
                ));
            } catch (\Throwable $e) {
                // Sem registo: a próxima sincronização tenta outra vez. Só vale
                // com QUEUE_CONNECTION=sync (o da plataforma): com uma fila
                // assíncrona notify() só enfileira, nunca lança aqui, e um
                // email falhado acaba em failed_jobs com o registo já escrito.
                $failedUsers++;
                Log::error('LF-100307: aviso de apólices em risco falhou', [
                    'user_id' => (int) $ownerId,
                    'policies' => $items->count(),
                    'error' => $e->getMessage(),
                ]);
                continue;
            }

            $now = now();
            PolicyRiskAlert::insertOrIgnore($items->map(fn (array $p) => [
                'policy_number' => $p['policy_number'],
                'user_id'       => (int) $ownerId,
                'report'        => $p['report'],
                'rvs_sync_id'   => $syncId,
                'notified_at'   => $now,
                'created_at'    => $now,
                'updated_at'    => $now,
            ])->all());

            $notifiedUsers++;
            $policies += $items->count();

            // LF-100330: as cópias para os outros destinatários do Admin. Depois
            // do registo: o registo diz «o dono já sabe», e uma cópia falhada
            // não é razão para voltar a avisar o dono na próxima sincronização.
            [$sent, $failed] = $this->sendCopies($owner, $payload);
            $copies += $sent;
            $failedCopies += $failed;
        }

        $summary = [
            'notified_users' => $notifiedUsers,
            'policies'       => $policies,
            'unassigned'     => $unassigned,
            'designer_owned' => $designerOwned,
            'failed_users'   => $failedUsers,
            'copies'         => $copies,
            'failed_copies'  => $failedCopies,
            'duration_ms'    => (int) round((hrtime(true) - $started) / 1e6),
        ];

        Log::info('LF-100307: avisos de apólices em risco após a sincronização RVS', $summary + [
            'rvs_sync_id' => $syncId,
        ]);

        // LF-100416: a contagem fica na própria sincronização. Desde que os
        // avisos passaram para depois da resposta (LF-100329) ninguém escrevia
        // rvs_syncs.at_risk_notified e a coluna ficava a 0 com consultores
        // avisados. Conta os utilizadores avisados (dono da carteira), como o
        // resumo acima; melhor esforço, porque os avisos já saíram. Uma segunda
        // passagem para a mesma sincronização (um «terminating» repetido) não
        // encontra ninguém por avisar: com 0 não se escreve nada (sem a guarda
        // um update apagava a contagem real — viu-se no teste), e se encontrar
        // alguém soma-se, em vez de substituir a contagem da primeira.
        if ($syncId !== null && $notifiedUsers > 0) {
            try {
                RvsSync::whereKey($syncId)->increment('at_risk_notified', $notifiedUsers);
            } catch (\Throwable $e) {
                Log::warning('LF-100416: contagem de avisos não ficou na sincronização RVS', [
                    'rvs_sync_id' => $syncId,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    /**
     * Email para os destinatários de Admin → Definições de Email que não são o
     * dono (o dono já recebeu o seu por notify()). Um try por destinatário.
     *
     * @return array{0: int, 1: int}  [enviadas, falhadas]
     */
    private function sendCopies(User $owner, array $payload): array
    {
        $sent = 0;
        $failed = 0;
        $ownerEmail = mb_strtolower(trim((string) $owner->email));

        foreach (PolicyPaymentAtRiskNotification::emailRecipients($owner) as $recipient) {
            $isOwner = $recipient instanceof User
                ? (int) $recipient->id === (int) $owner->id
                : mb_strtolower(trim($recipient)) === $ownerEmail;
            if ($isOwner) {
                continue;
            }

            try {
                // LF-100353 — a cópia da carteira de outro vai sem o tomador a
                // quem a lista o esconde (um Coordenador). Um endereço do Admin
                // que é de um utilizador decide pelo cargo desse utilizador.
                if ($recipient instanceof User) {
                    $recipient->notify(new PolicyPaymentAtRiskNotification(
                        PolicyPaymentAtRiskNotification::dataFor($recipient, $payload),
                    ));
                } else {
                    $asUser = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($recipient))])->first();
                    Notification::route('mail', $recipient)->notify(new PolicyPaymentAtRiskNotification(
                        PolicyPaymentAtRiskNotification::dataFor($asUser, $payload),
                    ));
                }
                $sent++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('LF-100330: cópia do aviso de apólices em risco falhou', [
                    'owner_user_id' => (int) $owner->id,
                    'recipient_user_id' => $recipient instanceof User ? (int) $recipient->id : null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [$sent, $failed];
    }

    /**
     * Uma entrada por apólice nos relatórios de risco: o pior relatório em que
     * aparece, os dias de atraso e o valor dos recibos desse relatório.
     *
     * @return Collection<string, array{policy_number: string, policy_id: int|null, owner_user_id: int|null, holder_name: string|null, report: string, days_overdue: int, amount: float}>
     */
    private function atRiskPolicies(): Collection
    {
        $severity = array_flip(self::REPORTS);

        return RvsSnapshotReceipt::query()
            ->whereIn('report', self::REPORTS)
            ->whereNotNull('policy_number')
            ->get(['policy_number', 'policy_id', 'owner_user_id', 'holder_name', 'report', 'days_overdue', 'premium_total'])
            ->groupBy('policy_number')
            ->map(function (Collection $receipts, $number) use ($severity) {
                $worstReport = $receipts->sortBy(fn ($r) => $severity[$r->report])->first()->report;
                $inWorst = $receipts->where('report', $worstReport);

                return [
                    'policy_number' => (string) $number,
                    'policy_id'     => $receipts->pluck('policy_id')->filter()->first(),
                    'owner_user_id' => $receipts->pluck('owner_user_id')->filter()->first(),
                    'holder_name'   => $receipts->pluck('holder_name')->filter()->first(),
                    'report'        => $worstReport,
                    'days_overdue'  => (int) $inWorst->max('days_overdue'),
                    'amount'        => round((float) $inWorst->sum('premium_total'), 2),
                ];
            });
    }

    /**
     * Apaga o registo das apólices que saíram de todos os relatórios de risco,
     * para que um regresso ao risco volte a avisar — e o do consultor que
     * deixou de ser o dono: o registo diz «o responsável ATUAL já sabe», e se
     * a apólice lhe voltar ainda em risco ele tem de ser avisado de novo.
     *
     * @param Collection<string, array> $atRisk  indexada pelo número da apólice
     */
    private function releaseRecovered(Collection $atRisk): void
    {
        $ids = PolicyRiskAlert::query()
            ->get(['id', 'policy_number', 'user_id'])
            ->reject(fn ($a) => $atRisk->has($a->policy_number)
                && (int) $atRisk[$a->policy_number]['owner_user_id'] === (int) $a->user_id)
            ->pluck('id');

        foreach ($ids->chunk(1000) as $chunk) {
            PolicyRiskAlert::whereIn('id', $chunk->all())->delete();
        }
    }

    /**
     * Dados da notificação: a lista (pior primeiro) e o destino do clique.
     *
     * @param Collection<int, array> $items
     */
    private function payload(Collection $items, User $owner): array
    {
        $severity = array_flip(self::REPORTS);

        $sorted = $items
            ->sortBy([
                fn ($a, $b) => $severity[$a['report']] <=> $severity[$b['report']],
                fn ($a, $b) => $b['days_overdue'] <=> $a['days_overdue'],
                fn ($a, $b) => strcmp($a['policy_number'], $b['policy_number']),
            ])
            ->values();

        $policies = $sorted->map(fn (array $p) => [
            'policy_id'     => $p['policy_id'] ? (int) $p['policy_id'] : null,
            'policy_number' => $p['policy_number'],
            'holder_name'   => $p['holder_name'],
            'report'        => $p['report'],
            'report_label'  => AtRiskPolicyService::CARDS[$p['report']] ?? $p['report'],
            'days_overdue'  => $p['days_overdue'],
            'amount'        => $p['amount'],
        ])->all();

        $first = $policies[0];

        return [
            'count'    => count($policies),
            'policies' => $policies,
            // Campos de uma só apólice, lidos pelo assunto do email e pelas
            // notificações antigas do sino quando só há uma.
            'policy_number' => count($policies) === 1 ? $first['policy_number'] : null,
            'holder_name'   => count($policies) === 1 ? $first['holder_name'] : null,
            'days_overdue'  => count($policies) === 1 ? $first['days_overdue'] : null,
            'url'           => $this->url($policies),
            // LF-100330: de quem é a carteira — decide no via() quem é o dono
            // (sino + email conforme o Admin) e quem é cópia (só email), e dá
            // o nome ao texto das cópias.
            'owner_user_id' => (int) $owner->id,
            'owner_name'    => $owner->name,
        ];
    }

    /**
     * Para onde leva o clique: a apólice, quando é só uma e a plataforma a
     * conhece; senão «Apólices em Risco» — pesquisada pelo número quando é uma
     * apólice só da Real Vida, ou no relatório de todas quando partilham um.
     * Caminho relativo: o sino navega dentro da SPA e o email junta-lhe o
     * domínio com url().
     */
    private function url(array $policies): string
    {
        if (count($policies) === 1) {
            $p = $policies[0];
            if ($p['policy_id']) {
                // LF-100389 (tabs): «Recibos», with the MB references (Resumo when there are none).
                return route('proposal.review-policy', ['id' => $p['policy_id'], 'tab' => 'recibos'], false);
            }

            return route('reminders.at-risk', ['search' => $p['policy_number']], false);
        }

        $reports = array_values(array_unique(array_column($policies, 'report')));

        return count($reports) === 1
            ? route('reminders.at-risk', ['card' => $reports[0]], false)
            : route('reminders.at-risk', [], false);
    }
}
