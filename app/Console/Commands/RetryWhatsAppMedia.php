<?php

namespace App\Console\Commands;

use App\Services\WhatsAppMediaService;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;

/**
 * Volta a pedir a descarga dos ficheiros WhatsApp que ficaram por descarregar
 * (LF-100371): uma falha de rede, um 5xx ou um 429 da Meta deixam a linha em
 * `pending` com a hora da próxima tentativa, e é este comando que a cumpre.
 *
 * Corre a cada minuto (routes/console.php). Cada linha tem no máximo
 * WhatsAppMediaService::MAX_ATTEMPTS tentativas; depois disso fica `failed` e a
 * conversa mostra o marcador de sempre (pedir o envio pela página de documentos).
 */
class RetryWhatsAppMedia extends Command
{
    protected $signature = 'whatsapp:retry-media {--limit=50 : Máximo de mensagens por execução}';

    protected $description = 'Repete as descargas de ficheiros WhatsApp que falharam (LF-100371)';

    public function handle(): int
    {
        // Com o interruptor desligado ou sem credenciais nada é descarregado:
        // as linhas ficam à espera até o canal voltar (e continuam a dizer «a
        // guardar…»), em vez de serem reservadas e recusadas a cada execução.
        if (! WhatsAppService::enabled() || ! WhatsAppService::configured()) {
            $this->info('WhatsApp desligado ou sem credenciais: nada a fazer.');

            return self::SUCCESS;
        }

        $abandoned = WhatsAppMediaService::finishAbandoned();

        $ids = WhatsAppMediaService::dueForRetry(max(1, (int) $this->option('limit')));

        foreach ($ids as $id) {
            // Aqui, dentro do comando, a tentativa corre já: não há resposta HTTP
            // para esperar, e com a fila `sync` um dispatch seria o mesmo.
            WhatsAppMediaService::attempt((int) $id);
        }

        $this->info('Tentativas: ' . count($ids) . '; abandonadas fechadas: ' . $abandoned);

        return self::SUCCESS;
    }
}
