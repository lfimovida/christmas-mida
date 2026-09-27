// LF-100369 B4 (mínimo) / U12 — manter o foco dentro de um diálogo feito à mão.
//
// Os pop-ups de aniversários e de apólices em risco recebiam o foco mas não o
// prendiam: em 12 Tabs, 5 iam para trás do fundo escuro, para links que não se
// vêem. Isto é o mínimo para esses diálogos (e para o menu lateral móvel dos
// processos) enquanto não migram para o Modal partilhado (B4, PR seguinte).
import { useEffect, useRef } from "react";

const FOCUSABLE = [
    "a[href]",
    "button:not([disabled])",
    "input:not([disabled]):not([type=hidden])",
    "select:not([disabled])",
    "textarea:not([disabled])",
    "[tabindex]:not([tabindex='-1'])",
].join(",");

export function focusablesIn(container) {
    if (!container || typeof container.querySelectorAll !== "function") return [];
    return Array.from(container.querySelectorAll(FOCUSABLE));
}

/**
 * Trata um keydown de Tab: se o foco sairia do contentor (ou já está fora),
 * volta ao primeiro/último elemento focável. Devolve true quando interveio.
 */
export function trapTab(event, container, active) {
    if (event.key !== "Tab" || !container) return false;
    const items = focusablesIn(container);
    if (items.length === 0) {
        event.preventDefault();
        return true;
    }
    const first = items[0];
    const last = items[items.length - 1];
    const inside = active != null && typeof container.contains === "function" && container.contains(active);

    if (event.shiftKey && (!inside || active === first)) {
        event.preventDefault();
        last.focus();
        return true;
    }
    if (!event.shiftKey && (!inside || active === last)) {
        event.preventDefault();
        first.focus();
        return true;
    }
    return false;
}

/**
 * Enquanto `active`, o Tab fica preso em `ref.current`, o Esc chama `onEscape`
 * (se houver) e, ao fechar, o foco volta a quem o tinha antes de abrir.
 */
export function useFocusTrap(ref, active, { onEscape } = {}) {
    const onEscapeRef = useRef(onEscape);
    onEscapeRef.current = onEscape;

    useEffect(() => {
        if (!active || typeof document === "undefined") return undefined;
        const opener = document.activeElement ?? null;

        const onKey = (e) => {
            if (e.key === "Escape" && onEscapeRef.current) {
                e.preventDefault?.();
                onEscapeRef.current();
                return;
            }
            trapTab(e, ref.current, document.activeElement);
        };

        document.addEventListener("keydown", onKey);
        return () => {
            document.removeEventListener("keydown", onKey);
            if (opener && typeof opener.focus === "function" && opener.isConnected !== false) {
                opener.focus();
            }
        };
    }, [active]);
}
