import * as React from "react";
import { Link } from "@inertiajs/react";
import { cn } from "@/lib/utils";
import { SelectBox } from "./select-box";

// LF-100728 (Plataforma 2.0) — uma linha de lista: a forma da tabela no
// telemóvel (Figma DS · Dados 703-5345, «List Row»; Padrões · Mobile (PWA)).
// À esquerda o `leading` (iniciais, ícone) e a caixa de seleção, se houver;
// ao centro o título (Label/L) e o subtítulo (Body/S, `fg-secondary`); à
// direita o estado (`aside`, p. ex. uma StatusPill) e uma nota curta (`meta`,
// Caption: «há 2 dias», «Hoje»), sempre em `fg-secondary`: o `fg-tertiary`
// não chega a 4,5:1 sobre branco.
//
// Com `href`, a linha inteira abre o registo: o título é o <Link> e um
// pseudo-elemento estica-o por cima da linha, para haver UM só link por linha
// (o leitor de ecrã não ouve o mesmo destino três vezes). A caixa de seleção
// fica por cima dele (z-10), por isso tocar-lhe seleciona e não navega.

const ListRow = React.forwardRef(
    (
        { title, subtitle, leading, aside, meta, href, selected, onSelectedChange, selectLabel, as: Comp = "li", className, ...props },
        ref,
    ) => {
        const selectable = typeof onSelectedChange === "function";
        const name =
            selectLabel ?? (typeof title === "string" ? `Selecionar ${title}` : "Selecionar linha");
        return (
            <Comp
                ref={ref}
                className={cn(
                    "relative flex items-start gap-3 px-4 py-3 transition-colors duration-150 motion-reduce:transition-none",
                    href && "hover:bg-surface-muted",
                    selected && "bg-surface-accent-subtle",
                    className,
                )}
                {...props}
            >
                {selectable && (
                    <SelectBox
                        className="relative z-10 mt-0.5"
                        checked={Boolean(selected)}
                        onCheckedChange={onSelectedChange}
                        label={name}
                    />
                )}
                {leading != null && <div className="shrink-0">{leading}</div>}
                <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-semibold leading-5 text-fg-primary">
                        {href ? (
                            <Link
                                href={href}
                                className="rounded-lg after:absolute after:inset-0 after:content-[''] focus-visible:outline-none focus-visible:after:ring-2 focus-visible:after:ring-inset focus-visible:after:ring-fg-primary"
                            >
                                {title}
                            </Link>
                        ) : (
                            title
                        )}
                    </p>
                    {subtitle && <p className="truncate text-xs leading-5 text-fg-secondary">{subtitle}</p>}
                </div>
                {(aside != null || meta != null) && (
                    <div className="flex shrink-0 flex-col items-end gap-1">
                        {aside}
                        {meta != null && <span className="text-xs leading-4 text-fg-secondary">{meta}</span>}
                    </div>
                )}
            </Comp>
        );
    },
);
ListRow.displayName = "ListRow";

export { ListRow };
