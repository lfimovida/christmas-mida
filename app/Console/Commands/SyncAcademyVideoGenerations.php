<?php

namespace App\Console\Commands;

use App\Models\AcademyVideoGeneration;
use App\Services\Academy\VideoGeneration\VideoGenerationService;
use App\Services\Academy\VideoGeneration\VideoWorkerClient;
use Illuminate\Console\Command;

/**
 * LF-100445 — volta a entregar ao worker os vídeos que ficaram `queued` (o
 * worker estava em baixo ou por configurar quando o staff os pediu), desiste
 * dos que esperam há mais de `give_up_minutes`, e dá por perdidos os que o
 * worker aceitou mas nunca devolveu (reiniciado a meio) ao fim de
 * `stale_hours`. Sem worker configurado só faz a parte das desistências.
 */
class SyncAcademyVideoGenerations extends Command
{
    protected $signature = 'academy:video-generations-sync';

    protected $description = 'Entrega ao worker os vídeos da Mida em espera e fecha os perdidos (LF-100445)';

    public function handle(VideoGenerationService $service, VideoWorkerClient $worker): int
    {
        $giveUp = now()->subMinutes(max(1, (int) config('services.academy_video.give_up_minutes', 60)));
        $stale = now()->subHours(max(1, (int) config('services.academy_video.stale_hours', 6)));

        $expired = 0;
        foreach (AcademyVideoGeneration::where('status', AcademyVideoGeneration::QUEUED)->where('created_at', '<', $giveUp)->get() as $g) {
            $service->failed($g, $g->error ? "Desistimos ao fim de {$g->attempts} tentativa(s): {$g->error}" : 'O gerador de vídeos não aceitou o pedido a tempo.');
            $expired++;
        }
        foreach (AcademyVideoGeneration::where('status', AcademyVideoGeneration::GENERATING)->where('dispatched_at', '<', $stale)->get() as $g) {
            $service->failed($g, 'O gerador aceitou o pedido mas nunca devolveu o vídeo.');
            $expired++;
        }

        $sent = 0;
        if ($worker->configured()) {
            foreach (AcademyVideoGeneration::where('status', AcademyVideoGeneration::QUEUED)->orderBy('id')->limit(20)->get() as $g) {
                if ($service->dispatch($g)) {
                    $sent++;
                }
            }
        }

        $this->info("Vídeos da Mida: {$sent} entregue(s) ao gerador, {$expired} dado(s) por falhado(s).");

        return self::SUCCESS;
    }
}
