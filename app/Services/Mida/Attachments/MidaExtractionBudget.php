<?php

namespace App\Services\Mida\Attachments;

/**
 * LF-1661 (revisão de segurança #996, C1) — o tempo e as chamadas à visão que
 * UM pedido de upload pode gastar a extrair texto. A extração corre dentro do
 * pedido (prod é mod_php, sem limite de tempo): sem isto, 5 PDFs digitalizados
 * com 10 verificações de visão de até 60 s cada prendiam um worker do Apache
 * durante muitos minutos e ocupavam as vagas de OCR da FINE.
 *
 * Um orçamento por pedido, partilhado por todos os ficheiros. Quando acaba, o
 * extrator falha para o lado seguro: uma página que devia ir ao teste de CC e
 * não foi conta como CC suspeito (o texto não sai), uma fotografia fica sem
 * texto, um ficheiro que começa depois do prazo fica sem texto.
 */
final class MidaExtractionBudget
{
    /** Uma chamada à visão com menos tempo do que isto já não vale a pena. */
    public const MIN_CALL_SECONDS = 5;

    private readonly float $deadline;

    private int $visionCallsLeft;

    /** @var \Closure(): float relógio monótono em segundos (os testes trocam-no). */
    private readonly \Closure $clock;

    public function __construct(?int $seconds = null, ?int $visionCalls = null, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $seconds ??= (int) config('services.mida.chat_uploads_budget_seconds', 90);
        $visionCalls ??= (int) config('services.mida.chat_uploads_budget_vision_calls', 10);
        $this->deadline = $this->now() + max(1, $seconds);
        $this->visionCallsLeft = max(0, $visionCalls);
    }

    public function secondsLeft(): int
    {
        return max(0, (int) floor($this->deadline - $this->now()));
    }

    public function expired(): bool
    {
        return $this->secondsLeft() <= 0;
    }

    /**
     * Reserva uma chamada à visão. Devolve o tempo que essa chamada pode
     * gastar (no máximo $cap segundos), ou null quando já não há orçamento.
     */
    public function takeVisionCall(int $cap = 60): ?int
    {
        $left = $this->secondsLeft();
        if ($this->visionCallsLeft <= 0 || $left < self::MIN_CALL_SECONDS) {
            return null;
        }
        $this->visionCallsLeft--;

        return min($cap, $left);
    }

    private function now(): float
    {
        return (float) ($this->clock)();
    }
}
