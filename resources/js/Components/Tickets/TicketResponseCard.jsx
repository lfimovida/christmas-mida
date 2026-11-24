import PrimaryButton from "@/Components/PrimaryButton";
import { formatTicketDate } from "@/lib/tickets";

const VERDICT = { resolved: "Autor: Resolvido", unresolved: "Autor: Não resolvido" };

// Página do ticket (2026-11-24) — para quem gere: se a MIDA respondeu ou se o
// ticket precisa da equipa, o que o autor escolheu, e a ação seguinte
// («Fechar ticket» / «Atribuir a mim»). As duas ações usam a gestão de sempre.
export default function TicketResponseCard({ automation, authorFeedback, ticket, userId, managers = [], onClose, onAssignMe, busy = false }) {
    const state = automation?.state;
    if (!["queued", "answered", "escalated", "invalidated"].includes(state)) return null;

    const closed = ticket.is_closed || ticket.status === "fechado";
    const canAssignMe = state === "escalated" && !closed && ticket.assigned_to !== userId && managers.some((m) => m.id === userId);
    const tone = state === "answered" ? "bg-surface-positive-subtle" : state === "escalated" ? "bg-surface-caution-subtle" : "bg-white";
    const title = {
        answered: "Respondido pela MIDA",
        escalated: "Precisa de resposta da equipa",
        queued: "A MIDA está a analisar o pedido…",
        invalidated: "Análise MIDA invalidada",
    }[state];
    const titleTone = state === "answered" ? "text-fg-positive" : state === "escalated" ? "text-fg-caution" : "text-fg-primary";

    return (
        <section className={`rounded-lg shadow-sm p-5 space-y-2 ${tone}`} aria-label="Resposta">
            <div className="flex items-start justify-between gap-2">
                <h2 className="text-sm font-bold uppercase text-fg-secondary">Resposta</h2>
                {automation.completed_at && <span className="text-xs text-fg-secondary">{formatTicketDate(automation.completed_at)}</span>}
            </div>
            <p className={`font-bold ${titleTone}`}>{title}</p>
            {state === "answered" && (
                <p className="text-sm text-fg-primary">{VERDICT[authorFeedback] ?? "O autor ainda não respondeu."}</p>
            )}
            {state !== "answered" && automation.explanation && (
                <p className="text-sm text-fg-primary whitespace-pre-wrap break-words">{automation.explanation}</p>
            )}
            {state === "answered" && !closed && (
                <PrimaryButton type="button" disabled={busy} onClick={onClose} className="w-full">Fechar ticket</PrimaryButton>
            )}
            {canAssignMe && (
                <PrimaryButton type="button" disabled={busy} onClick={onAssignMe} className="w-full">Atribuir a mim</PrimaryButton>
            )}
        </section>
    );
}
