<?php

namespace App\Jobs;

use App\Services\WhatsAppMediaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Descarrega da Meta o ficheiro de uma mensagem WhatsApp recebida (LF-100371).
 *
 * Uma tentativa por execução ($tries = 1): as repetições estão na linha
 * (media_attempts / media_next_attempt_at) e são o `whatsapp:retry-media` que as
 * volta a pedir. Assim funcionam com a fila `sync` de dev e prod, onde o `$tries`
 * de um job não repetiria nada, e continuam a funcionar no dia em que houver um
 * worker. WhatsAppMediaService::attempt() nunca lança.
 */
class DownloadWhatsAppMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $messageId)
    {
    }

    public function handle(): void
    {
        WhatsAppMediaService::attempt($this->messageId);
    }
}
