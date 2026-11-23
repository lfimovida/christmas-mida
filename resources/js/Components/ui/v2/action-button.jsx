import * as React from "react";
import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";
import { FOCUS_RING } from "./focus";

// LF-100729 (Plataforma 2.0) — o botão secundário pequeno dos componentes 2.0
// (cápsula cinzenta, Label/M): o «Apanhar» do ActionRow, o «Ligar ao Rui» do
// Banner, o «Limpar filtros» do EmptyState. Um só sítio para a forma, para os
// três não divergirem.
//
// `href` → <Link> do Inertia (navega, e corre o `onClick` se houver);
// `onClick` sozinho → <button type="button">.
// Sem nenhum dos dois devolve null: um botão que não faz nada não se desenha.
// Altura (LF-1687): 44 px no telemóvel (alvo de toque), 32 px a partir de `sm`.

export const SECONDARY_ACTION_CLASS =
    "inline-flex min-h-11 shrink-0 items-center justify-center rounded-full bg-action-secondary px-3 py-1 text-sm font-semibold text-fg-primary transition-colors duration-150 motion-reduce:transition-none hover:bg-action-secondary-hover sm:min-h-8";

const ActionButton = React.forwardRef(({ href, onClick, className, children, ...props }, ref) => {
    const cls = cn(SECONDARY_ACTION_CLASS, FOCUS_RING, className);
    if (href) {
        // o onClick também passa ao link (p. ex. medir ou fechar um painel antes de navegar)
        return (
            <Link ref={ref} href={href} onClick={onClick} {...props} className={cls}>
                {children}
            </Link>
        );
    }
    if (typeof onClick === "function") {
        return (
            <button ref={ref} type="button" onClick={onClick} {...props} className={cls}>
                {children}
            </button>
        );
    }
    return null;
});
ActionButton.displayName = "ActionButton";

export { ActionButton };
