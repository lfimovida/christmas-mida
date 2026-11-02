<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Parceiro(a) de Negócio — contacto reutilizável ("memória de contactos", como
 * os BankContact), NÃO um utilizador da plataforma (decisão da reunião de
 * 13/08): sem login, sem papel, sem acesso. Um contacto pode estar associado a
 * vários processos (proposals.business_partner_id) e serve de destinatário
 * (email) das mensagens do canal do processo. Chave natural: email
 * (updateOrCreate reutiliza o contacto em vez de o duplicar).
 *
 * LF-1106 — a Gestora de Crédito (CreditTeamManager) só vê os contactos que
 * tem em business_partner_user (que criou ou associou, ou de processos dela);
 * a Super Gestora (CreditManager) e o CEO veem todos (decisão de 28/08). Os
 * outros papéis que associam no seu próprio processo (consultor, LF-100085)
 * continuam a ver a memória toda, como o LF-100085 escolheu. O parceiro de um
 * processo continua visível no detalhe desse processo.
 */
class BusinessPartner extends Model
{
    protected $guarded = [];

    /** The role whose contacts are scoped (LF-1106). */
    public const SCOPED_ROLE = 'CreditTeamManager';

    /** Roles that see every contact even if they also hold SCOPED_ROLE. */
    public const SEES_ALL_ROLES = ['CreditManager', 'CEO'];

    public function proposals()
    {
        return $this->hasMany(Proposal::class, 'business_partner_id');
    }

    public static function seesAll(?User $user): bool
    {
        return $user !== null
            && (!$user->hasRole(self::SCOPED_ROLE) || $user->hasAnyRole(self::SEES_ALL_ROLES));
    }

    /** The contacts $user may pick: a GC's own, everyone else all of them. */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if (self::seesAll($user)) {
            return $query;
        }
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('id', DB::table('business_partner_user')
            ->select('business_partner_id')
            ->where('user_id', $user->id));
    }

    public function isVisibleTo(?User $user): bool
    {
        return static::query()->visibleTo($user)->whereKey($this->id)->exists();
    }

    /** Make this contact one of theirs (idempotent; nulls ignored). */
    public function grantTo(?int ...$userIds): void
    {
        $now = now();
        $rows = collect($userIds)->filter()->unique()->map(fn ($id) => [
            'business_partner_id' => $this->id,
            'user_id' => (int) $id,
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all();
        if ($rows !== []) {
            DB::table('business_partner_user')->insertOrIgnore($rows);
        }
    }
}
