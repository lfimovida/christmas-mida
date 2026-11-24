<?php

namespace App\Console\Commands;

use App\Services\Mida\Attachments\MidaAttachmentStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * LF-1661 (decisão D2 a do André, 10/11) — os ficheiros enviados no chat da
 * Mida que nunca foram arquivados num processo saem ao fim de 30 dias
 * (expires_at), ficheiro e texto; e também os que uma limpeza anterior não
 * conseguiu tirar do disco (linha sem conversa, ou expires_at = agora).
 *
 * Corre sempre, também com MIDA_CHAT_UPLOADS_ENABLED desligada: só apaga.
 */
class PurgeMidaAttachments extends Command
{
    protected $signature = 'mida:purge-attachments';

    protected $description = 'Apaga os anexos do chat da Mida nunca arquivados, 30 dias depois do envio (LF-1661).';

    public function handle(): int
    {
        $failed = MidaAttachmentStore::purgeExpired();
        if ($failed > 0) {
            Log::error('Mida: anexos do chat ficaram no disco; nova tentativa amanhã', ['failed' => $failed]);
            $this->error("failed={$failed}");

            return self::FAILURE;
        }
        $this->info('ok');

        return self::SUCCESS;
    }
}
