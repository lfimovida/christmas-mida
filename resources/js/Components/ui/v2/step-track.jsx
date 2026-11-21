// LF-100772: Step track from the 2.0 kit. No frame of its own in the Figma
// design system; drawn from the screens that need it (Figma P2 insurance
// proposal, 5 steps; P4 financing proposal; month close «passo 2 de 6»).
// Shows where someone is in a fixed sequence. Read-only: it does not navigate.
//
// - steps: [{ label }] (or plain strings). current: index of the step in
//   progress (0-based). Steps before it are done, after it are upcoming.
//   current >= steps.length means everything is done; a non-number counts as 0.
// - label names the list for screen readers (default «Passos»).
// - orientation «horizontal» (default): circles joined by a line. Under sm
//   (phone) the step names are hidden and one line says «Passo 2 de 5 · Dados
//   pessoais», so 5–6 steps fit at 390 px; from sm up each circle has its name
//   under it. «vertical»: a list with the name always beside the circle (the
//   month close's 6 steps in a side card).
// - Done: dark circle with a white tick. Current: gold circle with the number,
//   aria-current="step", name in bold. Upcoming: outlined circle, grey number.
//   Done steps say «concluído» to screen readers and the current one is
//   announced by aria-current, so colour is never the only carrier of meaning.
// Fazer: up to ~6 steps with short names (one or two words).
// Evitar: using it as navigation (it has no links); more than one current step;
// long names (they wrap under the circles on desktop).
// 2.0 tokens (design-tokens.js semantic: action-*, line-*, fg-*). Radius:
// rounded-full only.
import { Check } from "lucide-react";
import { cn } from "@/lib/utils";

export function stepState(index, current) {
    if (index < current) return "done";
    if (index === current) return "current";
    return "upcoming";
}

export function normaliseSteps(steps) {
    return (Array.isArray(steps) ? steps : [])
        .filter((s) => s !== null && s !== undefined && s !== false)
        .map((s) => (typeof s === "object" ? { ...s, label: s.label ?? "" } : { label: String(s) }));
}

export function normaliseCurrent(current, total) {
    const n = typeof current === "number" && Number.isFinite(current) ? Math.floor(current) : 0;
    return Math.min(Math.max(n, 0), total);
}

// The current step is announced by aria-current="step"; writing it too would
// make screen readers say it twice.
const SR_STATE = { done: ", concluído", current: "", upcoming: "" };

function Dot({ state, number }) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                "flex size-7 shrink-0 items-center justify-center rounded-full border text-xs font-semibold tabular-nums",
                state === "done" && "border-action-selected bg-action-selected text-fg-inverse",
                state === "current" && "border-action-primary bg-action-primary text-fg-on-accent",
                state === "upcoming" && "border-line-strong bg-surface-raised text-fg-secondary"
            )}
        >
            {state === "done" ? <Check className="size-4" strokeWidth={3} /> : number}
        </span>
    );
}

export default function StepTrack({ steps, current = 0, label = "Passos", orientation = "horizontal", className, ...props }) {
    const list = normaliseSteps(steps);
    const total = list.length;
    const cur = normaliseCurrent(current, total);
    const vertical = orientation === "vertical";
    const curStep = cur < total ? list[cur] : null;

    const items = list.map((step, i) => {
        const state = stepState(i, cur);
        const last = i === total - 1;
        return (
            <li
                key={i}
                data-step={state}
                aria-current={state === "current" ? "step" : undefined}
                className={cn(
                    "relative flex min-w-0",
                    vertical ? "items-start gap-3 pb-4 last:pb-0" : "flex-1 flex-col items-center gap-1"
                )}
            >
                {!last ? (
                    <span
                        aria-hidden="true"
                        data-step-line=""
                        className={cn(
                            "absolute",
                            vertical ? "left-3.5 top-7 bottom-0 w-0.5 -translate-x-1/2" : "left-1/2 top-3.5 h-0.5 w-full -translate-y-1/2",
                            i < cur ? "bg-action-selected" : "bg-line"
                        )}
                    />
                ) : null}
                <span className="relative">
                    <Dot state={state} number={i + 1} />
                </span>
                <span
                    className={cn(
                        "min-w-0 break-words text-sm",
                        vertical ? "pt-1 text-left" : "sr-only sm:not-sr-only sm:text-center sm:text-xs",
                        state === "current" ? "font-semibold text-fg-primary" : state === "done" ? "text-fg-primary" : "text-fg-secondary"
                    )}
                >
                    {step.label}
                    {SR_STATE[state] ? <span className="sr-only">{SR_STATE[state]}</span> : null}
                </span>
            </li>
        );
    });

    return (
        <div className={className} data-step-track={vertical ? "vertical" : "horizontal"}>
            <ol {...props} aria-label={props["aria-label"] ?? label} className={cn("flex", vertical ? "flex-col" : "items-start")}>
                {items}
            </ol>
            {!vertical && total > 0 ? (
                <p aria-hidden="true" className="mt-2 text-sm text-fg-secondary sm:hidden">
                    {curStep ? (
                        <>
                            Passo {cur + 1} de {total} · <span className="font-semibold text-fg-primary">{curStep.label}</span>
                        </>
                    ) : (
                        <>Concluído · {total} de {total}</>
                    )}
                </p>
            ) : null}
        </div>
    );
}
