<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1393 — uma alteração a «recebe comissões» / «recebe salário» de uma
 * pessoa: valor antes e depois, a partir de que mês, quem mudou e quando
 * (created_at). Só se acrescenta; nada a edita nem a apaga.
 */
class UserPayFlagChange extends Model
{
    protected $guarded = [];

    protected $casts = [
        'old_value' => 'boolean',
        'new_value' => 'boolean',
        'effective_from' => 'date',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by_user_id');
    }
}
