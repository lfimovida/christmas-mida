import * as React from "react";
import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";
import { FOCUS_RING } from "./focus";

// LF-1682 (Plataforma 2.0, A3) — uma linha do «Precisa de ti» (Figma 231-7768):
// o quê (Label/L), o contexto (Body/S, `fg-secondary`) e UM botão que leva
// onde a coisa se faz («Apanhar», «Abrir», «Validar»…).
//
// `href` → <Link> do Inertia (navega); `onAction` → <button>. Sem nenhum dos
// dois não há botão (a linha fica só informativa). No telemóvel o botão tem
// 44 px de altura (alvo de toque, LF-1687); a partir de `sm` os 32 px do Figma.
// O nome acessível do botão
// junta o rótulo e o título («Apanhar: Nuno Batista · lead nova no centro»),
// porque numa lista de cinco «Abrir» o rótulo sozinho não diz qual.

const ACTION_CLASS =
    "inline-flex min-h-11 shrink-0 items-center justify-center rounded-full bg-action-secondary px-3 py-1 text-sm font-semibold text-fg-primary transition-colors duration-150 motion-reduce:transition-none hover:bg-action-secondary-hover sm:min-h-8";

const ActionRow = React.forwardRef(
    ({ title, description, actionLabel, actionAriaLabel, href, onAction, as: Comp = "li", className, ...props }, ref) => {
        // Só se compõe com texto; com JSX no rótulo ou no título, quem chama
        // passa `actionAriaLabel` (sem ele fica o texto visível do botão).
        const name =
            actionAriaLabel ??
            (typeof actionLabel === "string" && typeof title === "string" ? `${actionLabel}: ${title}` : undefined);
        let action = null;
        if (actionLabel && href) {
            action = (
                <Link href={href} aria-label={name} className={cn(ACTION_CLASS, FOCUS_RING)}>
                    {actionLabel}
                </Link>
            );
        } else if (actionLabel && onAction) {
            action = (
                <button type="button" onClick={onAction} aria-label={name} className={cn(ACTION_CLASS, FOCUS_RING)}>
                    {actionLabel}
                </button>
            );
        }
        return (
            <Comp ref={ref} className={cn("flex items-center justify-between gap-3 py-2.5", className)} {...props}>
                <div className="min-w-0">
                    <p className="text-sm font-semibold leading-5 text-fg-primary">{title}</p>
                    {description && <p className="text-xs leading-5 text-fg-secondary">{description}</p>}
                </div>
                {action}
            </Comp>
        );
    },
);
ActionRow.displayName = "ActionRow";

export { ActionRow };
