<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * O email que UM titular recebeu num envio «Enviar email ao cliente», e o seu
 * link «Responder com o documento assinado» (LF-1459).
 *
 * O link é a mecânica da página de documentos (/docs/{token}): 64 caracteres
 * aleatórios são o acesso, sem login; retirada RGPD = 404; processo fechado =
 * recusa com mensagem; escrita debaixo do bloqueio do processo. Aceita várias
 * respostas (até MAX_REPLY_FILES de cada vez, MAX_LINK_FILES no total) até
 * expirar (REPLY_DAYS) ou até a gestora o fechar. O que chega fica no titular
 * deste link.
 */
class ProcessClientEmailLink extends Model
{
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /** Dias durante os quais o link aceita ficheiros. */
    public const REPLY_DAYS = 30;

    /** Teto de ficheiros por link, somadas todas as respostas. */
    public const MAX_LINK_FILES = 20;

    protected $guarded = [];

    protected $hidden = ['token'];

    protected $casts = [
        'expires_at' => 'datetime',
        'closed_at' => 'datetime',
        'last_reply_at' => 'datetime',
    ];

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::where('token', $token)->exists());

        return $token;
    }

    public function email()
    {
        return $this->belongsTo(ProcessClientEmail::class, 'process_client_email_id');
    }

    public function holder()
    {
        return $this->belongsTo(AccountHolder::class, 'account_holder_id');
    }

    public function replies()
    {
        return $this->hasMany(ProcessClientEmailAttachment::class, 'process_client_email_link_id')
            ->where('source', ProcessClientEmailAttachment::SOURCE_REPLY);
    }

    public function expired(): bool
    {
        return $this->expires_at === null || $this->expires_at->isPast();
    }
}
