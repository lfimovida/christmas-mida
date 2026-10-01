<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A caixa @lfimovida.pt que uma gestora ligou à plataforma (LF-100372).
 *
 * A palavra-passe é guardada com o cast `encrypted` (encrypter do Laravel,
 * APP_KEY) e está em $hidden: nunca sai num toArray()/JSON, e nenhuma página a
 * volta a mostrar. Rodar a APP_KEY sem reencriptar esta coluna torna-a
 * ilegível — a leitura falha como uma falha de autenticação e a gestora é
 * avisada para voltar a ligar a caixa.
 *
 * Desligar a caixa APAGA a linha (e a credencial com ela). Os emails já
 * ligados a processos ficam: são dados do processo.
 */
class UserMailbox extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_AUTH_FAILED = 'auth_failed';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = [
        'password'        => 'encrypted',
        'folders'         => 'array',
        'connected_at'    => 'datetime',
        'last_polled_at'  => 'datetime',
        'last_success_at' => 'datetime',
        'next_poll_at'    => 'datetime',
        'last_error_at'   => 'datetime',
        'alerted_at'      => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
