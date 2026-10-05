<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Um ficheiro ligado a um email ao cliente (LF-1459):
 *  - upload: carregado na hora pela equipa (cifrado, no disco privado, na
 *    pasta do processo);
 *  - document: um documento do processo anexado por id (o ficheiro é o do
 *    documento; esta linha só diz que seguiu);
 *  - reply: um documento assinado que o cliente devolveu pelo link (o ficheiro
 *    é um Document do processo, pendente de validação).
 */
class ProcessClientEmailAttachment extends Model
{
    public const SOURCE_UPLOAD = 'upload';
    public const SOURCE_DOCUMENT = 'document';
    public const SOURCE_REPLY = 'reply';

    protected $guarded = [];

    protected $casts = [
        'purged_at' => 'datetime',
    ];

    public function email()
    {
        return $this->belongsTo(ProcessClientEmail::class, 'process_client_email_id');
    }

    public function document()
    {
        return $this->belongsTo(Document::class);
    }
}
