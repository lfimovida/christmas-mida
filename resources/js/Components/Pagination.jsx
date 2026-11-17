import { Button } from "@/Components/ui/button";
import { cn } from "@/lib/utils";
import { clampPage, pageWindow } from "@/lib/clientPagination";
import { formatCountPt } from "@/lib/formatPt";
import { ChevronLeft, ChevronRight } from "lucide-react";

// LF-100369 F6 — navegação entre páginas de uma lista paginada no cliente.
// «Página X de Y», anterior/seguinte e os números vizinhos; a página atual leva
// aria-current="page". Não guarda estado: quem a usa passa `page` e recebe
// `onPageChange(n)`.
export default function Pagination({ page, pageCount, range, onPageChange, className = "", label = "Paginação" }) {
    const last = Math.max(1, pageCount || 1);
    const current = clampPage(page, last);
    if (last <= 1) return null;

    const go = (n) => {
        const target = clampPage(n, last);
        if (target !== current) onPageChange?.(target);
    };

    return (
        <nav aria-label={label} className={cn("flex flex-col items-center gap-2", className)}>
            <p className="text-sm text-neutral-700" aria-live="polite">
                {range
                    ? `${formatCountPt(range.from)}–${formatCountPt(range.to)} de ${formatCountPt(range.total)}`
                    : `Página ${current} de ${last}`}
            </p>
            <ul className="flex flex-wrap items-center justify-center gap-1">
                <li>
                    <Button variant="secondary" size="sm"
                        type="button"
                        onClick={() => go(current - 1)}
                        disabled={current <= 1}
                        aria-label="Página anterior"
                    >
                        <ChevronLeft size={16} aria-hidden="true" />
                        <span className="hidden sm:inline">Anterior</span>
                    </Button>
                </li>
                {pageWindow(current, last).map((n, i) =>
                    n === null ? (
                        <li key={`gap-${i}`} aria-hidden="true" className="px-1 text-neutral-600">
                            …
                        </li>
                    ) : (
                        <li key={n}>
                            <Button
                                type="button"
                                variant={n === current ? "dark" : "ghost"}
                                size="sm"
                                className="min-w-8"
                                onClick={() => go(n)}
                                aria-current={n === current ? "page" : undefined}
                                aria-label={`Página ${n}`}
                            >
                                {n}
                            </Button>
                        </li>
                    )
                )}
                <li>
                    <Button variant="secondary" size="sm"
                        type="button"
                        onClick={() => go(current + 1)}
                        disabled={current >= last}
                        aria-label="Página seguinte"
                    >
                        <span className="hidden sm:inline">Seguinte</span>
                        <ChevronRight size={16} aria-hidden="true" />
                    </Button>
                </li>
            </ul>
        </nav>
    );
}
