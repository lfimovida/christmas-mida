import * as React from "react";
import { cn } from "@/lib/utils";

// LF-100731 (Plataforma 2.0) — a barra de progresso fina (Figma DS · Dados,
// «Progress Bar»: 4 px, calha `chart/track`; «Compromisso 1 000 € · 76%» do
// CEO, módulos da Academia, documentos de um processo de crédito).
//
// Tons: accent (dourado, por omissão) · positive · negative · caution ·
// inverse. A cor nunca é a única pista: quem a usa escreve o número ao lado
// («76%», «3 de 5»), porque a calha clara tem pouco contraste sobre branco.
//
// Acessível como role="progressbar" com aria-valuenow/min/max; dê-lhe um nome
// com `label` (aria-label) ou `labelledBy` (id do texto visível), e um
// `valueText` quando o número sozinho não diz tudo («3 de 5 documentos»).

export const PROGRESS_TONES = {
    accent: "bg-status-accent",
    positive: "bg-status-positive",
    negative: "bg-status-negative",
    caution: "bg-status-caution",
    inverse: "bg-surface-inverse",
};

/** value/max → 0..100, limitado; sem número (null, "", NaN) → null (barra vazia, sem aria-valuenow). */
export function clampPercent(value, max = 100) {
    if (value === null || value === undefined || value === "") return null;
    const v = Number(value);
    const m = Number(max);
    if (!Number.isFinite(v) || !Number.isFinite(m) || m <= 0) return null;
    return Math.min(100, Math.max(0, (v / m) * 100));
}

const ProgressBar = React.forwardRef(
    ({ value, max = 100, tone = "accent", label, labelledBy, valueText, className, ...props }, ref) => {
        const pct = clampPercent(value, max);
        const known = pct !== null;
        return (
            <div
                ref={ref}
                role="progressbar"
                aria-label={labelledBy ? undefined : label}
                aria-labelledby={labelledBy}
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={known ? Math.round(pct) : undefined}
                aria-valuetext={valueText}
                className={cn("h-1 w-full overflow-hidden rounded-full bg-chart-track", className)}
                {...props}
            >
                {known && pct > 0 && (
                    <div
                        className={cn("h-full rounded-full", PROGRESS_TONES[tone] ?? PROGRESS_TONES.accent)}
                        style={{ width: `${+pct.toFixed(2)}%` }}
                    />
                )}
            </div>
        );
    },
);
ProgressBar.displayName = "ProgressBar";

export { ProgressBar };
