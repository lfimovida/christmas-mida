<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Um envio «Enviar email ao cliente» a partir do processo (LF-1459): quem
 * escreveu, o assunto, o texto, os anexos e a quem foi.
 *
 * Cada titular destinatário recebe o SEU email, com o SEU link «Responder com
 * o documento assinado» (ProcessClientEmailLink); a cópia ao consultor sai à
 * parte, sem link — um link partilhado deixava o primeiro a responder fechar a
 * porta ao outro titular, e o consultor responder como se fosse o cliente
 * (revisão B do #529).
 */
class ProcessClientEmail extends Model
{
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /** LF-1469: saiu pela caixa ligada de quem enviou (SMTP dela, fica nos Enviados). */
    public const VIA_MAILBOX = 'mailbox';
    /** LF-1469: saiu pelo SMTP da plataforma, em nome da GC atribuída ou dos financiamentos. */
    public const VIA_PLATFORM = 'platform';

    protected $guarded = [];

    protected $casts = [
        'recipients' => 'array',
        'sent_at' => 'datetime',
        'purged_at' => 'datetime',
    ];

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

    public function links()
    {
        return $this->hasMany(ProcessClientEmailLink::class);
    }

    /** Pasta do processo no disco privado onde vivem os ficheiros destes emails. */
    public static function directoryFor(Proposal|int $proposal): string
    {
        return 'proposals/' . ($proposal instanceof Proposal ? $proposal->id : $proposal) . '/client-emails';
    }
}
