// LF-100772: Checklist Item from the 2.0 kit (Figma «Design System ·
// Componentes», Dados, node 703-5345, «Checklist Item»). A read-only line of a
// list of things that must be there (required documents per product, training
// steps, month-close steps). It shows state; it is not a form checkbox (use a
// real <input type="checkbox"> when the person ticks it).
//
// - Checklist: the list. `label` names it for screen readers («Documentos
//   obrigatórios»); required, dev builds warn without it. Children are
//   ChecklistItem. `showCount` writes «2 de 5» above the list.
// - ChecklistItem: `label` (the thing), `done` (Figma State Done | Pending),
//   optional `hint` (one short line under the label: «Falta enviar», «Enviado a
//   12/11») and `action` (a small button for a pending line: «Pedir»).
// - Done: dark box with a white tick. Pending: empty box, fg-secondary border
//   (≥ 3:1, WCAG 1.4.11).
//   The state is also written for screen readers («concluído» / «em falta»), so
//   colour and the tick are never the only carriers of meaning.
// Fazer: the list of required documents for each product.
// Evitar: letting someone move on with pending lines without saying which ones
// and why (write the hint).
// 2.0 tokens (design-tokens.js semantic: action-*, line-*, fg-*). Radius:
// box rounded-none. The Figma box has ~4 px corners, but the guard allows only
// none/lg/2xl/full and rounded-lg turns a 20 px box into a circle that reads
// as a radio button (seen in Chrome at 390). Revisit with the corners choice (F2).
import { Children, Fragment, isValidElement, useId } from "react";
import { Check } from "lucide-react";
import { cn } from "@/lib/utils";

export function ChecklistItem({ label, done = false, hint, action, className, ...props }) {
    return (
        <li
            {...props}
            data-checklist-item={done ? "done" : "pending"}
            className={cn("flex min-h-11 items-start gap-3 py-2", className)}
        >
            <span
                aria-hidden="true"
                className={cn(
                    "mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-none border",
                    done ? "border-action-selected bg-action-selected text-fg-inverse" : "border-fg-secondary bg-surface-raised"
                )}
            >
                {done ? <Check className="size-3.5" strokeWidth={3} /> : null}
            </span>
            <span className="min-w-0 flex-1">
                <span className="block break-words text-sm font-medium text-fg-primary">{label}</span>
                <span className="sr-only">{done ? ", concluído" : ", em falta"}</span>
                {hint ? <span className="block break-words text-xs text-fg-secondary">{hint}</span> : null}
            </span>
            {action ? <span className="shrink-0">{action}</span> : null}
        </li>
    );
}

// Counts ChecklistItem children (also inside fragments); done = done=true.
export function checklistCount(children) {
    let done = 0;
    let total = 0;
    const walk = (nodes) =>
        Children.forEach(nodes, (child) => {
            if (!isValidElement(child)) return;
            if (child.type === Fragment) return walk(child.props.children);
            if (child.type !== ChecklistItem) return;
            total += 1;
            if (child.props?.done) done += 1;
        });
    walk(children);
    return { done, total };
}

export default function Checklist({ label, showCount = false, className, children, ...props }) {
    if (import.meta.env?.DEV && !label && !props["aria-label"] && !props["aria-labelledby"]) {
        console.warn("Checklist: pass `label` or `aria-labelledby` (the list needs an accessible name).");
    }
    const { done, total } = checklistCount(children);
    const countId = useId();
    return (
        <div className={className} data-checklist="">
            {showCount ? (
                <p id={countId} className="mb-1 text-xs font-medium text-fg-secondary tabular-nums">
                    {done} de {total}
                </p>
            ) : null}
            <ul {...props} role="list" aria-label={label ?? props["aria-label"]} aria-describedby={showCount ? countId : props["aria-describedby"]} className="divide-y divide-line-subtle">
                {children}
            </ul>
        </div>
    );
}
