<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class RoleHistory extends Model
{
    protected $table = 'role_history';

    protected $guarded = [];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }

    /**
     * Scope to get only current (active) role entries.
     */
    public function scopeCurrent($query)
    {
        return $query->whereNull('end_date');
    }

    /**
     * Get the role a user had at a specific date.
     * Returns the most recent role that was active at that date.
     */
    public static function roleAt(User $user, Carbon $date): ?string
    {
        return self::where('user_id', $user->id)
            ->where('start_date', '<=', $date)
            ->where(fn($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $date))
            ->orderBy('start_date', 'desc')
            ->value('role_name');
    }

    /**
     * O papel com que se calcula a comissão de um utilizador numa data: o do
     * role_history nessa data, ou o papel atual quando o histórico não a
     * cobre. Regra única do gerador, do conversor e da exclusão dos
     * Coordenadores Nacionais (LF-1475) — para nunca divergirem.
     */
    public static function commissionRoleAt(User $user, Carbon $date): ?string
    {
        return self::roleAt($user, $date) ?? $user->getRoleNames()->first();
    }

    /**
     * Get the first date a user had a non-Trainee role.
     * This represents their "entry date" for wallet calculations.
     */
    public static function firstNonTraineeDate(User $user): ?Carbon
    {
        $record = self::where('user_id', $user->id)
            ->where('role_name', '!=', 'Trainee')
            ->orderBy('start_date', 'asc')
            ->first();

        return $record?->start_date;
    }
}
