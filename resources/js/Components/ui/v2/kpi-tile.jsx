import * as React from "react";
import { cn } from "@/lib/utils";
import { Sparkline } from "./sparkline";

// LF-1682 (Plataforma 2.0, A3) — o indicador do topo das páginas iniciais
// (Figma 231-7768: «Prémios de seguros · este mês 760 € — Compromisso 1 000 €»,
// com a linha de tendência à direita). Rótulo (Caption), valor (Numeric/L),
// nota por baixo e, opcional, a variação (`delta`) e a linha de tendência.
//
// A linha é decorativa (aria-hidden): quem lê com leitor de ecrã ouve o rótulo,
// o valor, a variação e a nota — a mesma informação, por palavras.

// Por omissão subir é bom e descer é mau; `delta.tone` inverte quando não é
// («Processos em atraso ▲ 3» → tone: "negative").
const TONE_TEXT = { positive: "text-fg-positive", negative: "text-fg-negative", neutral: "text-fg-secondary" };
const DEFAULT_TONE = { up: "positive", down: "negative", flat: "neutral" };
const DELTA_ARROW = { up: "▲", down: "▼", flat: "–" };
const DELTA_WORD = { up: "subiu", down: "desceu", flat: "sem variação" };

const KpiTile = React.forwardRef(({ label, value, note, delta, trend, className, ...props }, ref) => {
    const dir = delta && DEFAULT_TONE[delta.direction] ? delta.direction : null;
    const tone = dir ? (TONE_TEXT[delta.tone] ? delta.tone : DEFAULT_TONE[dir]) : "neutral";
    return (
        <div
            ref={ref}
            className={cn(
                "flex min-w-0 flex-col rounded-2xl border border-line-subtle bg-surface-raised p-4 text-fg-primary shadow-sm sm:p-5",
                className,
            )}
            {...props}
        >
            <p className="truncate text-xs leading-4 text-fg-secondary">{label}</p>
            <div className="mt-1 flex items-end justify-between gap-3">
                <p className="text-3xl font-semibold leading-9 tracking-tight text-fg-primary">{value}</p>
                <Sparkline values={trend} tone={tone} className="mb-1" />
            </div>
            {(dir || note) && (
                <p className="mt-1 text-xs leading-4 text-fg-secondary">
                    {dir && (
                        <span className={cn("mr-1 font-medium", TONE_TEXT[tone])}>
                            <span aria-hidden="true">{DELTA_ARROW[dir]} </span>
                            <span className="sr-only">{DELTA_WORD[dir]} </span>
                            {delta.value}
                        </span>
                    )}
                    {note}
                </p>
            )}
        </div>
    );
});
KpiTile.displayName = "KpiTile";

export { KpiTile };
