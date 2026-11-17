import * as React from "react";
import { cn } from "@/lib/utils";

// LF-1682 (Plataforma 2.0, A3) — a pastilha de estado (Figma DS · Dados
// 703-5345; «Cliente / Gestora / Banco / Tu» em 231-7768). Fundo suave do
// estado + texto forte do mesmo estado; o ponto usa `status-*`.
// Contraste do texto sobre o fundo suave ≥ 4,5:1 em todos os tons (ver o teste).

export const PILL_TONES = {
    positive: { pill: "bg-surface-positive-subtle text-fg-positive", dot: "bg-status-positive" },
    caution: { pill: "bg-surface-caution-subtle text-fg-caution", dot: "bg-status-caution" },
    negative: { pill: "bg-surface-negative-subtle text-fg-negative", dot: "bg-status-negative" },
    info: { pill: "bg-surface-info-subtle text-fg-info", dot: "bg-status-info" },
    accent: { pill: "bg-surface-accent-subtle text-fg-accent", dot: "bg-status-accent" },
    neutral: { pill: "bg-surface-muted text-fg-secondary", dot: "bg-status-neutral" },
};

const StatusPill = React.forwardRef(({ tone = "neutral", dot = false, className, children, ...props }, ref) => {
    const t = PILL_TONES[tone] ?? PILL_TONES.neutral;
    return (
        <span
            ref={ref}
            className={cn(
                "inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium leading-4",
                t.pill,
                className,
            )}
            {...props}
        >
            {dot && <span aria-hidden="true" className={cn("h-1.5 w-1.5 shrink-0 rounded-full", t.dot)} />}
            {children}
        </span>
    );
});
StatusPill.displayName = "StatusPill";

export { StatusPill };
