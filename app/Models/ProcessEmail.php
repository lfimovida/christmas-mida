<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Um email da caixa de uma gestora, lido na caixa dela ou enviado por ela
 * (LF-100372). Só texto: o HTML de um email nunca é guardado nem desenhado.
 * Ver App\Services\ProcessEmail\MailboxPoller para como entra.
 *
 * LF-100454: com proposal_id = NULL é um email da caixa que não está ligado a
 * nenhum processo — só a dona o vê (página Email), não entra em nenhuma
 * timeline e é apagado com a caixa (MailboxRetention). Ligado a um processo
 * (pelo poller, ou à mão: matched_by = manual) é um email do processo.
 */
class ProcessEmail extends Model
{
    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const MATCHED_BY_TOKEN = 'token';
    public const MATCHED_BY_REPLY = 'reply';
    public const MATCHED_BY_PLATFORM = 'platform';
    /** LF-100454: ligado à mão pela dona da caixa («Ligar a um processo»). */
    public const MATCHED_BY_MANUAL = 'manual';

    /** A pasta de um email que saiu da plataforma (não foi lido de uma caixa). */
    public const FOLDER_PLATFORM = 'platform';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function (self $email): void {
            if (array_diff(array_keys($email->getDirty()), ['read_at', 'updated_at']) !== []) {
                app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('process_email', (int) $email->id);
            }
        });
        static::updated(function (self $email): void {
            if (array_diff(array_keys($email->getChanges()), ['read_at', 'updated_at']) !== []) {
                app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('process_email', (int) $email->id);
            }
        });
        static::deleting(fn (self $email) => app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('process_email', (int) $email->id));
        static::deleted(fn (self $email) => app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('process_email', (int) $email->id));
    }

    protected $casts = [
        'to'        => 'array',
        'cc'        => 'array',
        'truncated' => 'boolean',
        'has_attachments' => 'boolean',
        'sent_at'   => 'datetime',
        'read_at'   => 'datetime',
        'purged_at' => 'datetime',
    ];

    /**
     * Uma linha de ÍNDICE da caixa (LF-100454): sem processo, sem texto, não
     * expurgada. É só isto que a limpeza da caixa (MailboxRetention) alcança:
     * uma linha que outro fluxo ou o expurgo RGPD deixou de propósito (com
     * texto, ou com purged_at) nunca é apagada por ela.
     */
    public function scopeIndexOnly($query)
    {
        return $query->whereNull('proposal_id')->whereNull('body_text')->whereNull('purged_at');
    }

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
