<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\Funding;
use App\Models\Proposal;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\CreditSide;
use App\Support\RouteRoleGate;

/**
 * LF-1687 (C1 §3, linha 2) — «{N} escrituras por marcar»: processos de crédito
 * na etapa «Escriturado» ainda sem linha em fundings. É a fila de
 * /financeira/escriturados (FinancialEscrituradosController::index), a MESMA
 * contagem que DashboardController::close mostra no passo 2 do fecho — aqui
 * sem o fecho à volta (o stepper de 6 passos fica fora da v1 da página inicial
 * do CEO; a Direção Financeira continua a receber commission_close_step).
 *
 * Guarda: o `role:` da própria rota (RouteRoleGate), como o cartão da página
 * inicial de hoje — mudar os papéis em routes/web.php muda isto ao mesmo tempo.
 */
final class DeedsToRegisterProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'deeds_to_register';
    }

    public function label(): string
    {
        return 'Escrituras por marcar';
    }

    public function priority(): int
    {
        return 6;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return RouteRoleGate::allows($user, 'financial.escriturados');
    }

    /** A fila, sem período: a mesma consulta de FinancialEscrituradosController::index. */
    public static function query()
    {
        return Proposal::where('business_sector_id', CreditSide::CREDIT_SECTOR_ID)
            ->where('stage', 'Escriturado')
            ->whereNotIn('id', Funding::whereNotNull('proposal_id')->select('proposal_id'));
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $count = (int) self::query()->count();
        if ($count < 1) {
            return $this->empty();
        }

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: $this->plural($count, 'escritura por marcar', 'escrituras por marcar'),
            subtitle: 'Marca-as antes de gerar as comissões do mês.',
            actionLabel: 'Rever',
            url: route('financial.escriturados'),
            subjectType: 'deeds_to_register',
            subjectId: 0,
        ), $count);
    }
}
