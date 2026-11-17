import * as React from "react";
import { cn } from "@/lib/utils";

// LF-1682 (Plataforma 2.0, A3) — a coluna lateral das páginas 2.0 (Figma
// Padrões · Anatomia de uma página 259-1156; Fundamentos: aside 360 px, coluna
// principal com 560 px no mínimo, 16 px entre colunas, 12 px no telemóvel).
// Abaixo de `lg` (1024 px) a coluna lateral passa para BAIXO da principal: a
// ordem no HTML é a mesma da leitura (principal primeiro), por isso o teclado
// e o leitor de ecrã seguem a ordem que se vê em qualquer largura.

// Sem `aside` (null, undefined, false ou "") a coluna de 360 px não é
// reservada: a principal ocupa a largura toda (Vitor, revisão do #989).
const WithAside = React.forwardRef(({ aside, asideLabel, children, className, ...props }, ref) => {
    const hasAside = aside != null && aside !== false && aside !== "";
    return (
        <div
            ref={ref}
            className={cn("grid grid-cols-1 gap-3 sm:gap-4", hasAside && "lg:grid-cols-[minmax(0,1fr)_360px]", className)}
            {...props}
        >
            <div className="flex min-w-0 flex-col gap-3 sm:gap-4">{children}</div>
            {hasAside && (
                <aside aria-label={asideLabel} className="flex min-w-0 flex-col gap-3 sm:gap-4">
                    {aside}
                </aside>
            )}
        </div>
    );
});
WithAside.displayName = "WithAside";

export { WithAside };
