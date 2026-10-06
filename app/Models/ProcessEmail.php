<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Um email de um processo de crédito, lido na caixa de uma gestora ou enviado
 * por ela (LF-100372). Só texto: o HTML de um email nunca é guardado nem
 * desenhado. Ver App\Services\ProcessEmail\MailboxPoller para como entra.
 */
class ProcessEmail extends Model
{
    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const MATCHED_BY_TOKEN = 'token';
    public const MATCHED_BY_REPLY = 'reply';
    public const MATCHED_BY_PLATFORM = 'platform';

    /** A pasta de um email que saiu da plataforma (não foi lido de uma caixa). */
    public const FOLDER_PLATFORM = 'platform';

    protected $guarded = [];

    protected $casts = [
        'to'        => 'array',
        'cc'        => 'array',
        'truncated' => 'boolean',
        'sent_at'   => 'datetime',
        'read_at'   => 'datetime',
        'purged_at' => 'datetime',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function attachments()
    {
        return $this->hasMany(ProcessEmailAttachment::class);
    }

    /**
     * A chave de deduplicação de um Message-ID: sem os <>, em minúsculas.
     * Um email sem Message-ID recebe uma chave da sua posição na caixa.
     */
    public static function hashMessageId(?string $messageId): ?string
    {
        $id = strtolower(trim((string) $messageId, " \t<>"));

        return $id === '' ? null : sha1($id);
    }
}
