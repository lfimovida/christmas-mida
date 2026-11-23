import * as React from "react";
import { Check, Minus } from "lucide-react";
import { cn } from "@/lib/utils";

// LF-100728 (Plataforma 2.0) — a caixa de seleção das tabelas e das listas
// (Figma DS · Ações e campos 703-1118, «Checkbox»: Off / On / Indeterminate).
//
// Nativa (<input type="checkbox">), não Radix: o teclado (espaço), o
// formulário e o estado misto («algumas linhas selecionadas») vêm do browser,
// e o leitor de ecrã anuncia «misto» a partir de `indeterminate`, que só
// existe como propriedade do DOM (não há atributo HTML), por isso é escrito
// num efeito.
//
// Cantos retos: o `rounded-lg` (8 px) numa caixa de 20 px desenha um círculo,
// que se lê como um botão de rádio. O Figma pede 6 px (`sm`), que a guarda só
// aceita quando a escala de raios 2.0 for decidida (F2); até lá, reto.
//
// A caixa tem 20 px; a área de toque cresce para 44 px com um pseudo-elemento
// do <label> que a embrulha (WCAG 2.5.8), sem mexer no desenho da linha. No
// <input> não serviria: o Firefox não desenha ::before em campos.

const SelectBox = React.forwardRef(({ checked = false, indeterminate = false, onCheckedChange, label, className, ...props }, ref) => {
    const inner = React.useRef(null);
    React.useImperativeHandle(ref, () => inner.current);
    const mixed = indeterminate && !checked;
    React.useEffect(() => {
        if (inner.current) inner.current.indeterminate = mixed;
    }, [mixed]);
    return (
        <label className={cn("relative inline-flex h-5 w-5 shrink-0 cursor-pointer before:absolute before:-inset-3 before:content-['']", className)}>
            <input
                ref={inner}
                type="checkbox"
                aria-label={label}
                checked={checked}
                onChange={(e) => onCheckedChange?.(e.target.checked)}
                className={cn(
                    "peer relative h-5 w-5 cursor-pointer appearance-none rounded-none border border-icon-secondary bg-surface-raised",
                    "transition-colors duration-150 motion-reduce:transition-none",
                    "checked:border-action-selected checked:bg-action-selected",
                    "indeterminate:border-action-selected indeterminate:bg-action-selected",
                    "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fg-primary focus-visible:ring-offset-2 focus-visible:ring-offset-surface-raised",
                    "disabled:cursor-not-allowed disabled:opacity-50",
                )}
                {...props}
            />
            <Check
                aria-hidden="true"
                strokeWidth={3}
                className="pointer-events-none absolute inset-0.5 hidden h-4 w-4 text-fg-inverse peer-checked:block"
            />
            {mixed && (
                <Minus
                    aria-hidden="true"
                    strokeWidth={3}
                    className="pointer-events-none absolute inset-0.5 h-4 w-4 text-fg-inverse"
                />
            )}
        </label>
    );
});
SelectBox.displayName = "SelectBox";

export { SelectBox };
