<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1661 — um ficheiro enviado no chat da Mida (ver a migração e
 * App\Services\Mida\Attachments\MidaAttachmentStore). O nome original e o texto
 * extraído ficam cifrados; o ficheiro está cifrado no disco privado.
 */
class MidaAttachment extends Model
{
    protected $guarded = [];

    protected $hidden = ['original_name', 'extracted_text', 'path', 'sha256'];

    protected function casts(): array
    {
        return [
            'original_name' => 'encrypted',
            'extracted_text' => 'encrypted',
            'encrypted' => 'boolean',
            'cc_suspected' => 'boolean',
            'size' => 'integer',
            'page_count' => 'integer',
            'cc_unlocked_at' => 'datetime',
            'filed_at' => 'datetime',
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** Parece um CC e ainda não foi desbloqueado (titular + consentimento assinado). */
    public function ccLocked(): bool
    {
        return $this->cc_suspected && $this->cc_unlocked_at === null;
    }
}
