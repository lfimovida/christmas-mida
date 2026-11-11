import * as React from "react";
import { Search } from "lucide-react";
import { cn } from "@/lib/utils";
import { ActionButton } from "./action-button";

// LF-100729 (Plataforma 2.0) — o estado vazio (Figma DS · Avisos e janelas
// 703-6060, «Empty State»: «Sem resultados para "Tavares" · Confirme o NIF ou
// o telemóvel, ou limpe os filtros · Limpar filtros»). Aparece dentro do
// cartão da tabela ou da lista quando não há nada. O Figma diz: explica
// sempre porquê e oferece o passo seguinte; nunca uma tabela vazia só com
// cabeçalhos.
//
// Ícone num círculo (decorativo; por omissão a lupa), título (Heading/S),
// explicação (Body/S, `fg-secondary`) e uma ação opcional.
//
// Sem role por omissão, como o Banner. A DataTable embrulha-o num
// role="status" quando a lista fica vazia depois de um filtro.

const EmptyState = React.forwardRef(
    ({ title, children, icon: Icon = Search, actionLabel, href, onAction, actionAriaLabel, headingLevel, className, ...props }, ref) => {
        const Heading = headingLevel ? `h${Math.min(Math.max(Number(headingLevel) || 3, 2), 6)}` : "p";
        return (
            <div ref={ref} className={cn("flex flex-col items-center px-4 py-10 text-center", className)} {...props}>
                {Icon && (
                    <span className="mb-3 inline-flex h-10 w-10 items-center justify-center rounded-full bg-surface-muted">
                        <Icon aria-hidden="true" className="h-5 w-5 text-icon-secondary" />
                    </span>
                )}
                {title && <Heading className="text-sm font-semibold leading-5 text-fg-primary">{title}</Heading>}
                {children && <div className="mt-1 max-w-sm text-xs leading-5 text-fg-secondary">{children}</div>}
                {actionLabel && (
                    <ActionButton href={href} onClick={href ? undefined : onAction} aria-label={actionAriaLabel} className="mt-4">
                        {actionLabel}
                    </ActionButton>
                )}
            </div>
        );
    },
);
EmptyState.displayName = "EmptyState";

export { EmptyState };
