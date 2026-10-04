<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Um email que a equipa enviou ao cliente a partir do processo (LF-1459), e o
 * link «Responder com o documento assinado» que ele leva.
 *
 * O link é a mesma mecânica da página de documentos (/docs/{token}): um token
 * de 64 caracteres aleatórios é o acesso, sem login, e as mesmas guardas à
 * porta (retirada RGPD = 404, processo fechado = recusa com mensagem). Difere
 * em duas coisas, de propósito: tem prazo (REPLY_DAYS) e serve UMA resposta —
 * depois de o cliente enviar os ficheiros, a página diz que já os recebemos e
 * não aceita mais. Um link num email que fica na caixa do cliente (e na do
 * consultor em cópia) não pode ser uma porta aberta para sempre ao processo.
 */
class ProcessClientEmail extends Model
{
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /** Dias durante os quais o link de resposta aceita ficheiros. */
    public const REPLY_DAYS = 30;

    protected $guarded = [];

    protected $casts = [
        'recipients' => 'array',
        'reply_expires_at' => 'datetime',
        'replied_at' => 'datetime',
        'sent_at' => 'datetime',
        'purged_at' => 'datetime',
    ];

    /** O token nunca sai para o browser da equipa. */
    protected $hidden = ['reply_token'];

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::where('reply_token', $token)->exists());

        return $token;
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function attachments()
    {
        return $this->hasMany(ProcessClientEmailAttachment::class);
    }

    public function replyExpired(): bool
    {
        return $this->reply_expires_at === null || $this->reply_expires_at->isPast();
    }

    /** Pasta do processo no disco privado onde vivem os ficheiros destes emails. */
    public static function directoryFor(Proposal|int $proposal): string
    {
        return 'proposals/' . ($proposal instanceof Proposal ? $proposal->id : $proposal) . '/client-emails';
    }
}
