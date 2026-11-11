import * as React from "react";
import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";
import { FOCUS_RING } from "./focus";

// LF-100729 (Plataforma 2.0) — o botão secundário pequeno dos componentes 2.0
// (cápsula cinzenta, Label/M): o «Apanhar» do ActionRow, o «Ligar ao Rui» do
// Banner, o «Limpar filtros» do EmptyState. Um só sítio para a forma, para os
// três não divergirem.
//
// `href` → <Link> do Inertia (navega); `onClick` → <button type="button">.
// Sem nenhum dos dois devolve null: um botão que não faz nada não se desenha.

export const SECONDARY_ACTION_CLASS =
    "inline-flex min-h-8 shrink-0 items-center justify-center rounded-full bg-action-secondary px-3 py-1 text-sm font-semibold text-fg-primary transition-colors duration-150 motion-reduce:transition-none hover:bg-action-secondary-hover";

function ActionButton({ href, onClick, className, children, ...props }) {
    if (href) {
        return (
            <Link href={href} {...props} className={cn(SECONDARY_ACTION_CLASS, FOCUS_RING, className)}>
                {children}
            </Link>
        );
    }
    if (typeof onClick === "function") {
        return (
            <button type="button" onClick={onClick} {...props} className={cn(SECONDARY_ACTION_CLASS, FOCUS_RING, className)}>
                {children}
            </button>
        );
    }
    return null;
}

export { ActionButton };
