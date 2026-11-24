import * as React from "react";
import { cn } from "@/lib/utils";
import { formatCountPt } from "@/lib/formatPt";

// LF-100731 (Plataforma 2.0) — o gráfico de colunas pequeno das páginas
// iniciais (Figma DS · Dados, «Bar Column»: seis meses, a altura é o valor, o
// mês corrente a dourado `chart/bar-active`, os outros `chart/bar`; o valor por
// cima e o mês por baixo). Sem biblioteca: colunas em CSS. Gráficos com eixos,
// várias séries ou interação continuam no chart.js (Components/Chart.jsx).
//
// `data`: [{ label: "Jun", value: 760, active?: true }]. A escala começa no
// zero e vai até ao maior valor; negativos contam como zero (este gráfico é
// para contagens e montantes); sem valor (null, "") → «—» e sem coluna.
// A altura usa o valor tal como vem e o texto usa `formatValue` (por omissão
// inteiros): com decimais, passe um `formatValue` com a mesma precisão.
//
// Acessível como uma lista com nome (`caption`): cada item lê «Jun: 760» (e
// «, este mês» na coluna ativa). As colunas e os números visíveis são
// aria-hidden para não se ouvir tudo duas vezes.

const LABEL_ROW = 20; // leading-4 (16 px) + mb-1 (4 px)
const isBlank = (v) => v === null || v === undefined || v === "" || !Number.isFinite(Number(v));
// Math.round(-0.4) dá -0 e o Intl escreve «-0»: normaliza-se para 0 (o arredondamento é o mesmo do formatCountPt).
const formatBarValue = (v) => formatCountPt(Math.round(Number(v)) || 0);

/** Alturas em px (0..plot) de cada valor; sem valor → null; um valor > 0 nunca fica abaixo de 2 px. */
export function barHeights(values, plot = 80) {
    const nums = values.map((v) => (isBlank(v) ? null : Math.max(0, Number(v))));
    const top = Math.max(0, ...nums.filter((n) => n !== null));
    return nums.map((n) => {
        if (n === null) return null;
        if (top === 0 || n === 0) return 0;
        return Math.max(2, Math.round((n / top) * plot));
    });
}

const BarColumns = React.forwardRef(
    ({ data = [], caption, formatValue = formatBarValue, activeText = "este mês", plotHeight = 80, className, ...props }, ref) => {
        const rows = (Array.isArray(data) ? data : []).filter(Boolean);
        const heights = barHeights(rows.map((d) => d?.value), plotHeight);
        return (
            <ul ref={ref} role="list" aria-label={caption} className={cn("flex items-end gap-2", className)} {...props}>
                {rows.map((d, i) => {
                    const blank = heights[i] === null;
                    const text = blank ? "—" : formatValue(d.value);
                    return (
                        <li key={d.key ?? `${d.label}·${i}`} className="flex min-w-0 flex-1 flex-col items-center">
                            <span className="sr-only">
                                {d.label}: {blank ? "sem dados" : text}
                                {d.active ? `, ${activeText}` : ""}
                            </span>
                            {/* o número fica logo por cima da coluna: a caixa tem a altura da coluna maior + uma linha de texto */}
                            <span aria-hidden="true" className="flex w-full flex-col items-center justify-end" style={{ height: plotHeight + LABEL_ROW }}>
                                <span
                                    className={cn(
                                        "mb-1 max-w-full truncate text-xs leading-4 tabular-nums",
                                        d.active ? "font-semibold text-fg-primary" : "text-fg-secondary",
                                    )}
                                >
                                    {text}
                                </span>
                                {!blank && heights[i] > 0 && (
                                    <span
                                        className={cn(
                                            "block w-full max-w-[2.5rem] rounded-t-lg",
                                            d.active ? "bg-chart-bar-active" : "bg-chart-bar",
                                        )}
                                        style={{ height: heights[i] }}
                                    />
                                )}
                            </span>
                            <span aria-hidden="true" className="mt-1.5 max-w-full truncate text-xs leading-4 text-fg-secondary">
                                {d.label}
                            </span>
                        </li>
                    );
                })}
            </ul>
        );
    },
);
BarColumns.displayName = "BarColumns";

export { BarColumns };
