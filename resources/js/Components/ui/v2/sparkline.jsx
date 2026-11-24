import * as React from "react";
import { cn } from "@/lib/utils";

// LF-100731 (Plataforma 2.0) — a linha de tendência pequena (Figma 231-7768, à
// direita do KpiTile; DS · Dados). Saiu do KpiTile para ser usada também em
// linhas de lista e cartões das páginas iniciais, sem biblioteca de gráficos.
//
// Por omissão é decorativa (aria-hidden): quem a usa escreve ao lado, por
// palavras, o que ela mostra (valor, variação). Com `label` passa a ser uma
// imagem com nome (role="img"), para quando não há texto ao lado.

export const SPARKLINE_TONES = {
    positive: "stroke-status-positive",
    negative: "stroke-status-negative",
    neutral: "stroke-status-neutral",
    accent: "stroke-status-accent",
};

/** Pontos da polilinha (0..W × 0..H, y invertido) para os valores dados; null se não houver 2 números. */
export function sparklinePoints(values, width = 64, height = 24) {
    // null/'' são «sem dado», não zero: saem antes do Number().
    const v = (Array.isArray(values) ? values : [])
        .filter((x) => x !== null && x !== undefined && x !== "")
        .map(Number)
        .filter(Number.isFinite);
    if (v.length < 2) return null;
    const min = Math.min(...v);
    const span = Math.max(...v) - min || 1;
    const pad = 2;
    return v
        .map((y, i) => {
            const px = (i / (v.length - 1)) * width;
            const py = height - pad - ((y - min) / span) * (height - 2 * pad);
            return `${+px.toFixed(2)},${+py.toFixed(2)}`;
        })
        .join(" ");
}

/** Sem 2 números não desenha nada (devolve null): uma linha com um ponto não diz nada. */
const Sparkline = React.forwardRef(({ values, tone = "neutral", label, className, ...props }, ref) => {
    const points = sparklinePoints(values);
    if (!points) return null;
    const a11y = label ? { role: "img", "aria-label": label } : { "aria-hidden": "true" };
    return (
        <svg
            ref={ref}
            {...a11y}
            focusable="false"
            viewBox="0 0 64 24"
            className={cn("h-6 w-16 shrink-0 overflow-visible", className)}
            {...props}
        >
            <polyline
                points={points}
                fill="none"
                className={SPARKLINE_TONES[tone] ?? SPARKLINE_TONES.neutral}
                strokeWidth="1.5"
                strokeLinecap="round"
                strokeLinejoin="round"
                vectorEffect="non-scaling-stroke"
            />
        </svg>
    );
});
Sparkline.displayName = "Sparkline";

export { Sparkline };
