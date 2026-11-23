import * as React from "react";
import { cn } from "@/lib/utils";

// LF-100729 (Plataforma 2.0) — par rótulo → valor de um registo (Figma DS ·
// Dados 703-5345, «Detail Row»: «Telemóvel · 936 112 004»; a pré-visualização
// da lead; «Intervenientes» do processo de crédito 231-7783). O Figma diz:
// rótulo à esquerda em `fg-secondary`, valor à direita a escuro; não é para
// campos editáveis (esses abrem o formulário).
//
// Semântica: uma lista de descrição. `DetailList` é o <dl> (linhas separadas
// por um traço fino) e cada `DetailRow` é um <div> com <dt> e <dd>, que o
// HTML permite dentro de <dl>.
//
// Sem valor (null, undefined, "", false, NaN) escreve «—», para a linha não desaparecer
// nem parecer um erro. `numeric` alinha algarismos de largura fixa (montantes,
// taxas).

const EM_DASH = "—";
const isBlank = (v) => v === null || v === undefined || v === "" || v === false || Number.isNaN(v);

const DetailList = React.forwardRef(({ className, children, ...props }, ref) => (
    <dl ref={ref} className={cn("divide-y divide-line-subtle", className)} {...props}>
        {children}
    </dl>
));
DetailList.displayName = "DetailList";

const DetailRow = React.forwardRef(({ label, value, children, numeric = false, className, ...props }, ref) => {
    const content = children ?? value;
    const blank = isBlank(content);
    return (
        <div ref={ref} className={cn("flex items-baseline justify-between gap-4 py-2", className)} {...props}>
            <dt className="max-w-[50%] shrink-0 break-words text-xs leading-5 text-fg-secondary">{label}</dt>
            <dd
                className={cn(
                    "min-w-0 break-words text-right text-sm font-medium leading-5",
                    blank ? "text-fg-secondary" : "text-fg-primary",
                    numeric && "tabular-nums",
                )}
            >
                {blank ? EM_DASH : content}
            </dd>
        </div>
    );
});
DetailRow.displayName = "DetailRow";

export { DetailList, DetailRow };
