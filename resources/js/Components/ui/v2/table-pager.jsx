import * as React from "react";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { cn } from "@/lib/utils";
import { DEFAULT_PAGE_SIZE, clampPage, pageCountFor } from "@/lib/clientPagination";
import { formatCountPt } from "@/lib/formatPt";
import { FOCUS_RING } from "./focus";

// LF-100728 (Plataforma 2.0) — a paginação compacta da tabela (Figma DS ·
// Navegação 703-4768, «Pagination»: «1–9 de 9 ‹ ›», no cabeçalho do cartão,
// à direita). O Figma diz para não paginar listas com menos de 20 linhas:
// com uma só página não desenha nada.
//
// Os números vêm das mesmas funções do `Components/Pagination.jsx`
// (lib/clientPagination), por isso uma página fora do intervalo é corrigida da
// mesma maneira. Sem estado: quem a usa passa `page` e recebe
// `onPageChange(n)`.

export function rangeLabel(page, pageSize, total) {
    const n = Math.max(0, Math.floor(Number(total)) || 0);
    // o mesmo recurso do pageCountFor para um tamanho inválido, senão o rótulo
    // e o número de páginas contam com tamanhos diferentes
    const size = Number(pageSize) > 0 ? Math.floor(Number(pageSize)) : DEFAULT_PAGE_SIZE;
    const p = clampPage(page, pageCountFor(n, size));
    if (n === 0) return "0 de 0";
    const from = (p - 1) * size + 1;
    const to = Math.min(p * size, n);
    // formatCountPt agrupa também os 4 dígitos («1.382»), como o PHP e os
    // dashboards; o Intl pt-PT escreveria «1382».
    return `${formatCountPt(from)}–${formatCountPt(to)} de ${formatCountPt(n)}`;
}

const STEP =
    "inline-flex h-8 w-8 items-center justify-center rounded-full bg-action-secondary text-fg-primary transition-colors duration-150 motion-reduce:transition-none hover:bg-action-secondary-hover disabled:cursor-not-allowed disabled:opacity-50 disabled:hover:bg-action-secondary";

function TablePager({ page, pageSize, total, onPageChange, label = "Paginação da tabela", className }) {
    const last = pageCountFor(total, pageSize);
    if (last <= 1) return null;
    const current = clampPage(page, last);
    const go = (n) => {
        const target = clampPage(n, last);
        if (target !== current) onPageChange?.(target);
    };
    return (
        <nav aria-label={label} className={cn("flex items-center gap-2", className)}>
            <p className="whitespace-nowrap text-xs tabular-nums text-fg-secondary" aria-live="polite">
                {rangeLabel(current, pageSize, total)}
            </p>
            <button type="button" className={cn(STEP, FOCUS_RING)} onClick={() => go(current - 1)} disabled={current <= 1} aria-label="Página anterior">
                <ChevronLeft aria-hidden="true" className="h-4 w-4" />
            </button>
            <button type="button" className={cn(STEP, FOCUS_RING)} onClick={() => go(current + 1)} disabled={current >= last} aria-label="Página seguinte">
                <ChevronRight aria-hidden="true" className="h-4 w-4" />
            </button>
        </nav>
    );
}

export { TablePager };
