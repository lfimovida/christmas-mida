<?php

namespace App\Support;

use App\Models\User;
use App\Models\UserPayFlagChange;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * LF-1393 — os dois interruptores por pessoa: «recebe comissões» e «recebe
 * salário», com histórico (decisão do André de 20/09: por pessoa, não por
 * papel).
 *
 * O interruptor vale AO MÊS: cada alteração tem `effective_from` no dia 1 de
 * um mês e conta para esse mês e os seguintes. A comissão e o salário são
 * mensais, por isso não há meio-mês a decidir.
 *
 * O valor num mês:
 *  1. entre as alterações com effective_from <= esse mês, a GRAVADA MAIS
 *     RECENTEMENTE (maior id) dá o seu new_value. Uma alteração nova vale do
 *     seu mês para a frente e sobrepõe-se a uma agendada antes para um mês
 *     posterior (revisão do #822, LOW-4);
 *  2. sem nenhuma até lá, mas com alterações depois, vale o old_value da
 *     primeira dessas (o que estava antes de alguém mexer);
 *  3. sem histórico nenhum, a coluna em `users` (o valor inicial da
 *     migração, ou o que a ficha gravou ao criar a pessoa).
 *
 * A coluna em `users` só é escrita por uma alteração que já vale (mês
 * corrente ou passado); uma agendada não a mexe antes do tempo (LOW-3). Quem
 * precisa do valor de hoje lê valueAt, nunca a coluna (o menu «Os meus
 * recibos» recebe-o pelo HandleInertiaRequests).
 *
 * Quem lê: CommissionGenerator (e quem chama a geração), os Pagamentos
 * internos (PaymentsController::internal, SalaryPaymentController::store).
 */
final class PayFlags
{
    public const COMMISSIONS = 'receives_commissions';
    public const SALARY = 'receives_salary';
    public const FLAGS = [self::COMMISSIONS, self::SALARY];

    /** Os defaults das colunas (migração 2026_11_01_100000). */
    private const DEFAULTS = [self::COMMISSIONS => true, self::SALARY => false];

    /** Quem liga e desliga: as mesmas pessoas que gerem os salários e a carteira. */
    public const EDITOR_ROLES = ['CEO', 'FinancialDirector'];

    public static function canEdit(?User $actor): bool
    {
        return $actor !== null && $actor->hasAnyRole(self::EDITOR_ROLES);
    }

    public static function monthStart(int $year, int $month): Carbon
    {
        return Carbon::createFromDate($year, $month, 1)->startOfDay();
    }

    public static function receivesCommissions(User $user, int $year, int $month): bool
    {
        return self::valueAt($user, self::COMMISSIONS, self::monthStart($year, $month));
    }

    public static function receivesSalary(User $user, int $year, int $month): bool
    {
        return self::valueAt($user, self::SALARY, self::monthStart($year, $month));
    }

    public static function valueAt(User $user, string $flag, Carbon $date): bool
    {
        self::assertFlag($flag);
        $month = $date->copy()->startOfMonth()->toDateString();

        $last = UserPayFlagChange::where('user_id', $user->id)
            ->where('flag', $flag)
            ->where('effective_from', '<=', $month)
            ->orderByDesc('id')
            ->first();
        if ($last) {
            return (bool) $last->new_value;
        }

        $firstLater = UserPayFlagChange::where('user_id', $user->id)
            ->where('flag', $flag)
            ->orderBy('effective_from')
            ->orderBy('id')
            ->first();
        if ($firstLater) {
            return (bool) $firstLater->old_value;
        }

        // Um modelo acabado de criar (User::create sem refresh) não traz os
        // defaults da base: lê-se a coluna, nunca se assume «desligado».
        $value = $user->getAttribute($flag);
        if ($value === null && $user->exists) {
            $value = User::whereKey($user->id)->value($flag);
        }

        return (bool) ($value ?? self::DEFAULTS[$flag]);
    }

    /**
     * Grava uma alteração. A linha do utilizador fica trancada durante a
     * escrita, para duas alterações ao mesmo tempo não lerem o mesmo «antes».
     */
    public static function set(User $target, string $flag, bool $value, Carbon $effectiveFrom, User $actor): UserPayFlagChange
    {
        self::assertFlag($flag);
        $from = $effectiveFrom->copy()->startOfMonth()->startOfDay();

        return DB::transaction(function () use ($target, $flag, $value, $from, $actor) {
            $locked = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            $old = self::valueAt($locked, $flag, $from);

            $change = UserPayFlagChange::create([
                'user_id' => $locked->id,
                'flag' => $flag,
                'old_value' => $old,
                'new_value' => $value,
                'effective_from' => $from->toDateString(),
                'changed_by_user_id' => $actor->id,
            ]);

            if ($from->lte(Carbon::now()->startOfMonth())) {
                $locked->forceFill([$flag => $value])->save();
            }

            return $change;
        });
    }

    /**
     * Para a ficha: valor deste mês, alteração agendada (mês futuro) e o
     * histórico, do mais recente para o mais antigo.
     */
    public static function payload(User $user, ?User $viewer): array
    {
        $now = Carbon::now()->startOfMonth();
        $flags = [];
        foreach (self::FLAGS as $flag) {
            $current = self::valueAt($user, $flag, $now);
            $flags[$flag] = [
                'current' => $current,
                'scheduled' => self::nextChange($user, $flag, $now, $current),
            ];
        }

        $history = UserPayFlagChange::where('user_id', $user->id)
            ->with('changedBy:id,name')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (UserPayFlagChange $c) => [
                'id' => $c->id,
                'flag' => $c->flag,
                'old_value' => (bool) $c->old_value,
                'new_value' => (bool) $c->new_value,
                'from' => $c->effective_from->format('Y-m'),
                'changed_by' => $c->changedBy?->name,
                'created_at' => $c->created_at?->format('Y-m-d H:i'),
            ])
            ->values()
            ->all();

        return [
            'flags' => $flags,
            'history' => $history,
            'can_edit' => self::canEdit($viewer),
            // O mês mais antigo que se pode escolher (ver StaffController::updatePayFlag).
            'min_from' => $now->copy()->subMonthNoOverflow()->format('Y-m'),
        ];
    }

    /**
     * A primeira mudança de valor depois deste mês, já com as sobreposições
     * (uma agendada que outra mais recente anulou não aparece).
     */
    private static function nextChange(User $user, string $flag, Carbon $now, bool $current): ?array
    {
        $months = UserPayFlagChange::where('user_id', $user->id)
            ->where('flag', $flag)
            ->where('effective_from', '>', $now->toDateString())
            ->orderBy('effective_from')
            ->pluck('effective_from')
            ->unique(fn ($d) => $d->toDateString());
        foreach ($months as $from) {
            $value = self::valueAt($user, $flag, $from);
            if ($value !== $current) {
                return ['value' => $value, 'from' => $from->format('Y-m')];
            }
        }

        return null;
    }

    /**
     * Gravar $value a partir de $from muda alguma coisa? Não, só se o valor
     * já é esse em $from E em cada mês com uma alteração posterior (que esta,
     * por ser mais recente, viria sobrepor).
     */
    public static function wouldChange(User $user, string $flag, Carbon $from, bool $value): bool
    {
        $from = $from->copy()->startOfMonth();
        if (self::valueAt($user, $flag, $from) !== $value) {
            return true;
        }
        $later = UserPayFlagChange::where('user_id', $user->id)
            ->where('flag', $flag)
            ->where('effective_from', '>', $from->toDateString())
            ->pluck('effective_from');
        foreach ($later as $month) {
            if (self::valueAt($user, $flag, $month) !== $value) {
                return true;
            }
        }

        return false;
    }

    private static function assertFlag(string $flag): void
    {
        if (! in_array($flag, self::FLAGS, true)) {
            throw new InvalidArgumentException("Interruptor desconhecido: {$flag}");
        }
    }
}
