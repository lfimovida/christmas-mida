import * as React from "react";
import { cn } from "@/lib/utils";

// LF-1682 (Plataforma 2.0, A3) — o cartão do 2.0 (Figma DS · Dados 703-5345;
// Início por cargo 231-7768). Fundo `surface-raised`, borda `line-subtle`,
// raio 16 px (`rounded-2xl`), sombra de cartão (quase plana), 16 px de folga
// no telemóvel e 20 px a partir de `sm`.
//
// Cabeçalho opcional: título (Heading/M), subtítulo (Body/S, `fg-secondary`)
// e, à direita, uma contagem ou uma ação (`aside`).
// Não substitui o `ui/card.jsx` (shadcn, usado em 11 ecrãs): os ecrãs passam
// para este quando o seu redesenho 2.0 chega, atrás de uma flag.

const Card = React.forwardRef(
    ({ as: Comp = "section", title, subtitle, aside, headingLevel = 2, className, children, ...props }, ref) => {
        const titleId = React.useId();
        const Heading = `h${Math.min(Math.max(Number(headingLevel) || 2, 2), 6)}`;
        const hasHeader = title || subtitle || aside != null;
        // Só regiões com nome: num <div> genérico o aria-labelledby não conta (ARIA 1.2).
        const named = title && ["section", "article", "aside", "nav"].includes(Comp);
        return (
            <Comp
                ref={ref}
                aria-labelledby={named ? titleId : undefined}
                className={cn(
                    "rounded-2xl border border-line-subtle bg-surface-raised p-4 text-fg-primary shadow-sm sm:p-5",
                    className,
                )}
                {...props}
            >
                {hasHeader && (
                    <header className="mb-3 flex items-start justify-between gap-3">
                        <div className="min-w-0">
                            {title && (
                                <Heading id={titleId} className="text-base font-semibold leading-snug text-fg-primary">
                                    {title}
                                </Heading>
                            )}
                            {subtitle && <p className="mt-0.5 text-xs leading-5 text-fg-secondary">{subtitle}</p>}
                        </div>
                        {aside != null && <div className="shrink-0 text-sm text-fg-secondary">{aside}</div>}
                    </header>
                )}
                {children}
            </Comp>
        );
    },
);
Card.displayName = "Card";

export { Card };
