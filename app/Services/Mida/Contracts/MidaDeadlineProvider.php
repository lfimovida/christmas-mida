<?php

namespace App\Services\Mida\Contracts;

/**
 * LF-1524 — um provider que sabe até quando pode responder. A análise da FINE
 * corre no pedido web (240 s de prazo, Apache 300 s): cada pedido HTTP e cada
 * espera de 429 ficam limitados ao tempo que falta, e um pedido que já não
 * cabe não começa (MidaProviderException com status 408).
 */
interface MidaDeadlineProvider
{
    /** @param  float|null  $deadline  microtime(true) até quando; null = sem prazo (a Mida) */
    public function setDeadline(?float $deadline): void;
}
