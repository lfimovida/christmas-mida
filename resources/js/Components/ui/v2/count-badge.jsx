// LF-100757: Count Badge from the 2.0 kit (Figma «Design System · Componentes»,
// Ações e campos, node 703-1118). The counters on menu entries, filters and
// the bell.
//
// - tone: "neutral" (default) | "accent" | "inverse" | "onBand".
//   Accent only when the number means «needs action» (new leads, overdue).
// - Never shows 0 (or anything that is not a positive whole number): the
//   badge disappears instead (Figma: «Não mostres 0: esconde o contador»).
// - Above `max` (99) it reads «99+».
// - `srLabel` adds hidden text for screen readers, e.g. «leads novas», so a
//   lone number still has a meaning when read out.
//
// Colours use today's palette; once the 2.0 tokens (LF-100710, #987) are on
// main they move to the semantic names in the Figma (bg/accent, bg/subtle…).
import { cn } from "@/lib/utils";

const TONES = {
    neutral: "bg-neutral-100 text-neutral-700",
    accent: "bg-accent text-accent-foreground",
    inverse: "bg-neutral-900 text-white",
    onBand: "bg-white/15 text-white/80",
};

export const COUNT_BADGE_TONES = Object.keys(TONES);

export function countBadgeText(count, max = 99) {
    const n = Number(count);
    if (!Number.isFinite(n) || n < 1) return null;
    const whole = Math.floor(n);
    return whole > max ? `${max}+` : String(whole);
}

export default function CountBadge({ count, tone = "neutral", max = 99, srLabel, className, ...props }) {
    const text = countBadgeText(count, max);
    if (text === null) return null;
    return (
        <span
            data-count-badge={tone}
            className={cn(
                "inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full px-1.5 text-xs font-semibold leading-none tabular-nums",
                TONES[tone] ?? TONES.neutral,
                className
            )}
            {...props}
        >
            {text}
            {srLabel ? <span className="sr-only"> {srLabel}</span> : null}
        </span>
    );
}
