import * as React from "react";
import { cn } from "@/lib/utils";
import { ActionButton } from "./action-button";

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

const ActionRow = React.forwardRef(
    ({ title, description, actionLabel, actionAriaLabel, href, onAction, as: Comp = "li", className, ...props }, ref) => {
        // Só se compõe com texto; com JSX no rótulo ou no título, quem chama
        // passa `actionAriaLabel` (sem ele fica o texto visível do botão).
        const name =
            actionAriaLabel ??
            (typeof actionLabel === "string" && typeof title === "string" ? `${actionLabel}: ${title}` : undefined);
        const action = actionLabel ? (
            <ActionButton href={href} onClick={href ? undefined : onAction} aria-label={name}>
                {actionLabel}
            </ActionButton>
        ) : null;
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
