<?php

namespace App\Services\Reminders;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * LF-100307 — quando é que o contacto do cliente pode chegar a quem gere carteira.
 *
 * Regra do Francisco Barbosa (23/09/2026), que é regra e não sugestão:
 *
 *   «os contactos das pessoas só podem aparecer nas apólices em anulação,
 *   recibos anulados (fica para sempre), e apólices com atraso de pagamento.
 *   Nunca deve aparecer o contacto em apólices com recibos em cobrança sem
 *   recibos cobrados. Também deve aparecer no aniversário.»
 *
 * Porquê: um consultor com o contacto de um cliente em dia pode levá-lo consigo
 * (transferência de mediação/carteira). O contacto só se mostra quando há uma
 * razão operacional para ligar.
 *
 * Uma apólice tem razão para ligar quando QUALQUER uma destas fontes o diz:
 *   1. o snapshot RVS tem um recibo dela num dos relatórios REASON_REPORTS
 *      (atraso / em anulação / recibo anulado);
 *   2. a plataforma tem um recibo ANULADO dela (policy_payments, estado
 *      «cancelled») — é esta fonte que faz o «recibo anulado fica para sempre»:
 *      o snapshot é substituído a cada sincronização, o recibo em
 *      policy_payments não. Só o anulado: «atraso» e «em anulação» são estados
 *      de agora, e policy_payments só é escrito no fecho de comissões (mensal)
 *      e só muda um recibo quando um ficheiro posterior o traz de novo — um
 *      «overdue» lá guardado pode ter semanas e o recibo já estar pago (em dev,
 *      a 23/09: 11 apólices em cobrança ganhavam o telefone só por isso). Esses
 *      dois estados vêm apenas do snapshot, que é a fotografia actual;
 *      2b. um recibo que a Real Vida já mostrou ANULADO numa sincronização
 *      (rvs_cancelled_receipts, LF-100330) — o mesmo «para sempre» para o
 *      recibo anulado que sai do snapshot antes de um fecho de comissões o
 *      escrever em policy_payments; sem isto perdia-se;
 *   3. a apólice está anulada na plataforma (cancel_date preenchida).
 *
 * «Em cobrança» e «cobrado» não são razão. O aniversário é razão por si
 * (BirthdayReminderService / pop-up), por isso não passa por aqui.
 *
 * Quem vê tudo (CEO, Diretora Financeira, Coordenadora Administrativa) continua
 * a ver o contacto sempre; os Coordenadores nunca o veem (a mesma anonimização
 * que ProposalsController::anonymisesClientData aplica ao resto do cliente).
 */
class ClientContactVisibility
{
    /**
     * Relatórios RVS — e estados de policy_payments, que usam os mesmos nomes —
     * que dão razão para ligar ao cliente.
     */
    public const REASON_REPORTS = ['overdue', 'pending_cancellation', 'cancelled'];

    /**
     * Estados de policy_payments que dão razão PARA SEMPRE. Só o recibo anulado:
     * os outros são estados de agora e vêm do snapshot (ver acima).
     */
    public const PERMANENT_PAYMENT_STATUSES = ['cancelled'];

    /** Papéis que já veem a empresa toda e não perdem o contacto. */
    public const FULL_ACCESS_ROLES = ['CEO', 'FinancialDirector', 'AdministrativeCoordinator'];

    /** Papéis que nunca veem o cliente (mesma lista de anonymisesClientData). */
    public const NEVER_ROLES = ['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'];

    /** @var array<int,true> */
    private array $policyIds = [];

    /** @var array<string,true> */
    private array $policyNumbers = [];

    /**
     * LF-100324 — este papel não vê o cliente de todo: nem contacto, nem nome,
     * nem NIF. É a mesma lista que tira o contacto (NEVER_ROLES), não uma
     * segunda: quem nunca vê o telefone também não recebe quem é o tomador.
     */
    public static function hidesClientIdentity(?User $viewer): bool
    {
        return $viewer !== null && $viewer->hasAnyRole(self::NEVER_ROLES);
    }

    /**
     * LF-100353 — a apólice é da carteira de quem está a ver?
     *
     * O dono é o consultor da apólice na plataforma (policies.user_id, que o
     * snapshot RVS copia para owner_user_id). Sem dono não é de ninguém.
     */
    public static function ownsClient(?User $viewer, int|string|null $ownerUserId): bool
    {
        return $viewer !== null
            && $ownerUserId !== null && $ownerUserId !== ''
            && (int) $ownerUserId === (int) $viewer->id;
    }

    /**
     * LF-100353 — o predicado por linha: esconde o cliente (nome, NIF) DESTA
     * apólice a quem está a ver?
     *
     * Decisão do André (20/10, opção a): um Coordenador pode ter carteira
     * própria e vê o nome dos SEUS clientes. NEVER_ROLES continua a esconder
     * o cliente das apólices da equipa / dos outros, não as de que é dono.
     * É a função que a lista «Apólices em Risco» (e a Mida, que a lê) e o
     * sino de «Apólice em risco» usam — uma só, para que o sino nunca dê um
     * nome que a lista esconde, nem o contrário. O contacto (telefone) não
     * passa por aqui: segue allows(), que para estes papéis continua a dizer
     * não.
     */
    public static function hidesClientIdentityOf(?User $viewer, int|string|null $ownerUserId): bool
    {
        return self::hidesClientIdentity($viewer) && ! self::ownsClient($viewer, $ownerUserId);
    }

    /** O que o papel do utilizador decide antes de olhar para a apólice. */
    public static function roleVerdict(?User $viewer): ?bool
    {
        if (! $viewer) {
            return null;
        }
        if (self::hidesClientIdentity($viewer)) {
            return false;
        }
        if ($viewer->hasAnyRole(self::FULL_ACCESS_ROLES)) {
            return true;
        }

        return null;
    }

    /**
     * Carrega, de uma vez, que apólices do lote têm razão para ligar.
     *
     * @param iterable<int|null>    $policyIds
     * @param iterable<string|null> $policyNumbers
     */
    public static function for(iterable $policyIds, iterable $policyNumbers): self
    {
        $v = new self();

        $ids = collect($policyIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        $numbers = collect($policyNumbers)->map(fn ($n) => trim((string) $n))->filter()->unique()->values();

        // Os números da plataforma para os ids dados, e vice-versa, para que as
        // três fontes se cruzem seja qual for a chave que a linha trouxer.
        if ($ids->isNotEmpty() || $numbers->isNotEmpty()) {
            $policies = DB::table('policies')
                ->where(fn ($q) => $q
                    ->when($ids->isNotEmpty(), fn ($w) => $w->orWhereIn('id', $ids->all()))
                    ->when($numbers->isNotEmpty(), fn ($w) => $w->orWhereIn('number', $numbers->all())))
                ->get(['id', 'number', 'cancel_date']);

            $ids = $ids->merge($policies->pluck('id'))->map(fn ($id) => (int) $id)->unique()->values();
            $numbers = $numbers->merge($policies->pluck('number'))->map(fn ($n) => trim((string) $n))->filter()->unique()->values();

            // 3. Apólice anulada na plataforma.
            foreach ($policies as $p) {
                if ($p->cancel_date !== null) {
                    $v->mark((int) $p->id, $p->number);
                }
            }

            // 2. Recibo da plataforma anulado (fica para sempre).
            if ($ids->isNotEmpty()) {
                DB::table('policy_payments')
                    ->join('policies', 'policies.id', '=', 'policy_payments.policy_id')
                    ->whereIn('policy_payments.policy_id', $ids->all())
                    ->whereIn('policy_payments.payment_status', self::PERMANENT_PAYMENT_STATUSES)
                    ->distinct()
                    ->get(['policies.id', 'policies.number'])
                    ->each(fn ($r) => $v->mark((int) $r->id, $r->number));
            }

            // 2b. Recibo visto anulado numa sincronização RVS (fica para sempre).
            DB::table('rvs_cancelled_receipts')
                ->where(fn ($q) => $q
                    ->when($ids->isNotEmpty(), fn ($w) => $w->orWhereIn('policy_id', $ids->all()))
                    ->when($numbers->isNotEmpty(), fn ($w) => $w->orWhereIn('policy_number', $numbers->all())))
                ->distinct()
                ->get(['policy_id', 'policy_number'])
                ->each(fn ($r) => $v->mark($r->policy_id ? (int) $r->policy_id : null, $r->policy_number));

            // 1. Recibo no snapshot RVS num dos relatórios com razão.
            DB::table('rvs_snapshot_receipts')
                ->whereIn('report', self::REASON_REPORTS)
                ->where(fn ($q) => $q
                    ->when($ids->isNotEmpty(), fn ($w) => $w->orWhereIn('policy_id', $ids->all()))
                    ->when($numbers->isNotEmpty(), fn ($w) => $w->orWhereIn('policy_number', $numbers->all())))
                ->distinct()
                ->get(['policy_id', 'policy_number'])
                ->each(fn ($r) => $v->mark($r->policy_id ? (int) $r->policy_id : null, $r->policy_number));
        }

        return $v;
    }

    /** Há razão operacional para ligar ao cliente desta apólice? */
    public function hasReason(?int $policyId, ?string $policyNumber, ?string $report = null): bool
    {
        if ($report !== null && in_array($report, self::REASON_REPORTS, true)) {
            return true;
        }

        return ($policyId && isset($this->policyIds[$policyId]))
            || (trim((string) $policyNumber) !== '' && isset($this->policyNumbers[trim((string) $policyNumber)]));
    }

    /** O predicado completo: papel primeiro, razão depois. */
    public function allows(?User $viewer, ?int $policyId, ?string $policyNumber, ?string $report = null): bool
    {
        return self::roleVerdict($viewer) ?? $this->hasReason($policyId, $policyNumber, $report);
    }

    private function mark(?int $policyId, ?string $policyNumber): void
    {
        if ($policyId) {
            $this->policyIds[$policyId] = true;
        }
        $number = trim((string) $policyNumber);
        if ($number !== '') {
            $this->policyNumbers[$number] = true;
        }
    }
}
