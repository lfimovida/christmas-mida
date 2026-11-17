import * as React from "react";
import { Link } from "@inertiajs/react";
import { ArrowDown, ArrowUp, ArrowUpDown } from "lucide-react";
import { cn } from "@/lib/utils";
import { FOCUS_RING } from "./focus";
import { ListRow } from "./list-row";
import { SelectBox } from "./select-box";

// LF-100728 (Plataforma 2.0) — a tabela comum (Figma Padrões · «Common table
// (G-03)»; DS · Dados 703-5345: «Table Header Cell», «Table Cell», «List Row»).
// Vive dentro de um Card 2.0; a paginação compacta (TablePager) vai no lado
// direito do cabeçalho do cartão.
//
// Só desenha: não ordena, não filtra, não pagina, não guarda a seleção. Quem
// a usa passa as linhas já prontas e recebe `onSort(key)` e
// `selection.onChange(keys)`. Assim serve tanto as listas que chegam inteiras
// (paginadas no cliente, LF-100369 F6) como as paginadas no servidor.
//
// Colunas: `{ key, header, cell?(row), align?: "start"|"end", sortable?,
// primary?, className? }`. A coluna `primary` (ou a primeira) é o cabeçalho da
// linha (<th scope="row">) e leva o link de `rowHref(row)`, se houver: um link
// por linha, no nome, em vez de uma linha inteira clicável que o teclado não
// alcança. `align: "end"` é para números (alinhados à direita, algarismos de
// largura fixa).
//
// Telemóvel: com `mobileRow(row)` (devolve as props de um ListRow), abaixo de
// `md` a tabela dá lugar a uma lista de linhas; sem ele, a tabela desliza na
// horizontal dentro do cartão.

const SORT_ARIA = { asc: "ascending", desc: "descending" };

export function sortIconFor(column, sort) {
    if (!sort || sort.key !== column.key) return ArrowUpDown;
    return sort.direction === "desc" ? ArrowDown : ArrowUp;
}

// Seleção do cabeçalho: marca/desmarca as linhas VISÍVEIS (a página atual),
// nunca as que o utilizador não vê. Devolve a nova lista de chaves, pela
// ordem em que já estavam, com as novas no fim.
export function toggleAllKeys(selected, visibleKeys) {
    const current = Array.isArray(selected) ? selected : [];
    const allOn = visibleKeys.length > 0 && visibleKeys.every((k) => current.includes(k));
    if (allOn) return current.filter((k) => !visibleKeys.includes(k));
    return [...current, ...visibleKeys.filter((k) => !current.includes(k))];
}

export function toggleKey(selected, key, on) {
    const current = Array.isArray(selected) ? selected : [];
    if (on) return current.includes(key) ? current : [...current, key];
    return current.filter((k) => k !== key);
}

const keyOf = (row, rowKey) => (typeof rowKey === "function" ? rowKey(row) : row?.[rowKey]);
const textOf = (node) => (typeof node === "string" || typeof node === "number" ? String(node) : null);

function DataTable({
    columns = [],
    rows = [],
    rowKey = "id",
    caption,
    sort,
    onSort,
    selection,
    rowHref,
    rowActions,
    rowActionsLabel = "Ações",
    mobileRow,
    empty = "Sem resultados.",
    className,
}) {
    const list = Array.isArray(rows) ? rows : [];
    const cols = columns.filter(Boolean);
    const primaryKey = (cols.find((c) => c.primary) ?? cols[0])?.key;
    const selectable = Boolean(selection && typeof selection.onChange === "function");
    const selected = selectable ? selection.selected ?? [] : [];
    const visibleKeys = list.map((r) => keyOf(r, rowKey));
    if (import.meta.env?.DEV && list.length > 0 && visibleKeys.some((k) => k === undefined || k === null)) {
        // sem chave, todas as linhas ficam «undefined»: uma caixa seleciona tudo
        console.warn(`DataTable: rowKey «${typeof rowKey === "function" ? "fn" : rowKey}» não existe em todas as linhas.`);
    }
    const onCount = visibleKeys.filter((k) => selected.includes(k)).length;
    const allOn = list.length > 0 && onCount === list.length;
    const someOn = onCount > 0 && !allOn;
    const rowName = (row) => {
        const p = cols.find((c) => c.key === primaryKey);
        return textOf(p?.cell ? p.cell(row) : row?.[primaryKey]) ?? String(keyOf(row, rowKey));
    };

    if (list.length === 0) {
        // Texto → a frase simples de sempre; um nó (p. ex. <EmptyState>) entra
        // tal como vem, sem a folga, que o EmptyState já traz a sua.
        const plain = typeof empty === "string" || typeof empty === "number";
        return (
            <div className={cn(plain && "px-4 py-10 text-center text-sm text-fg-secondary", className) || undefined} role="status">
                {empty}
            </div>
        );
    }

    const table = (
        <div className={cn("overflow-x-auto", mobileRow && "hidden md:block")}>
            <table className="w-full border-collapse text-left text-sm">
                {caption && <caption className="sr-only">{caption}</caption>}
                <thead>
                    <tr className="border-b border-line-subtle bg-surface-muted">
                        {selectable && (
                            <th scope="col" className="w-10 px-3 py-2.5">
                                <SelectBox
                                    checked={allOn}
                                    indeterminate={someOn}
                                    onCheckedChange={() => selection.onChange(toggleAllKeys(selected, visibleKeys))}
                                    label={selection.allLabel ?? "Selecionar todas as linhas desta página"}
                                />
                            </th>
                        )}
                        {cols.map((col) => {
                            const active = sort && sort.key === col.key;
                            const Icon = sortIconFor(col, sort);
                            return (
                                <th
                                    key={col.key}
                                    scope="col"
                                    aria-sort={col.sortable && active ? SORT_ARIA[sort.direction] ?? "none" : undefined}
                                    className={cn(
                                        "whitespace-nowrap px-3 py-2.5 text-xs font-semibold leading-4 text-fg-secondary",
                                        col.align === "end" && "text-right",
                                        col.className,
                                    )}
                                >
                                    {col.sortable && typeof onSort === "function" ? (
                                        <button
                                            type="button"
                                            onClick={() => onSort(col.key)}
                                            className={cn(
                                                "-mx-1 inline-flex items-center gap-1 rounded-lg px-1 py-0.5 hover:text-fg-primary",
                                                col.align === "end" && "flex-row-reverse",
                                                active && "text-fg-primary",
                                                FOCUS_RING,
                                            )}
                                        >
                                            {col.header}
                                            <Icon aria-hidden="true" className="h-3.5 w-3.5" />
                                        </button>
                                    ) : (
                                        col.header
                                    )}
                                </th>
                            );
                        })}
                        {rowActions && (
                            <th scope="col" className="w-px px-3 py-2.5">
                                <span className="sr-only">{rowActionsLabel}</span>
                            </th>
                        )}
                    </tr>
                </thead>
                <tbody>
                    {list.map((row) => {
                        const k = keyOf(row, rowKey);
                        const isOn = selected.includes(k);
                        const href = rowHref?.(row);
                        return (
                            <tr
                                key={k}
                                className={cn(
                                    "border-b border-line-subtle transition-colors duration-150 last:border-b-0 motion-reduce:transition-none",
                                    isOn ? "bg-surface-accent-subtle" : "hover:bg-surface-muted",
                                )}
                            >
                                {selectable && (
                                    <td className="px-3 py-3 align-middle">
                                        <SelectBox
                                            checked={isOn}
                                            onCheckedChange={(on) => selection.onChange(toggleKey(selected, k, on))}
                                            label={selection.rowLabel?.(row) ?? `Selecionar ${rowName(row)}`}
                                        />
                                    </td>
                                )}
                                {cols.map((col) => {
                                    const content = col.cell ? col.cell(row) : row?.[col.key];
                                    const isPrimary = col.key === primaryKey;
                                    const Cell = isPrimary ? "th" : "td";
                                    return (
                                        <Cell
                                            key={col.key}
                                            scope={isPrimary ? "row" : undefined}
                                            className={cn(
                                                "px-3 py-3 align-middle text-fg-primary",
                                                isPrimary && "font-normal",
                                                col.align === "end" && "whitespace-nowrap text-right tabular-nums",
                                                col.className,
                                            )}
                                        >
                                            {isPrimary && href ? (
                                                <Link
                                                    href={href}
                                                    className={cn("rounded-lg font-semibold text-fg-primary hover:underline", FOCUS_RING)}
                                                >
                                                    {content}
                                                </Link>
                                            ) : (
                                                content
                                            )}
                                        </Cell>
                                    );
                                })}
                                {rowActions && <td className="px-3 py-3 text-right align-middle">{rowActions(row)}</td>}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );

    if (!mobileRow) return <div className={className}>{table}</div>;

    return (
        <div className={className}>
            {table}
            <ul className="divide-y divide-line-subtle md:hidden" aria-label={caption}>
                {list.map((row) => {
                    const k = keyOf(row, rowKey);
                    const p = mobileRow(row) ?? {};
                    return (
                        <ListRow
                            key={k}
                            {...p}
                            href={p.href ?? rowHref?.(row)}
                            {...(selectable
                                ? {
                                      selected: selected.includes(k),
                                      onSelectedChange: (on) => selection.onChange(toggleKey(selected, k, on)),
                                      selectLabel: selection.rowLabel?.(row) ?? `Selecionar ${rowName(row)}`,
                                  }
                                : {})}
                        />
                    );
                })}
            </ul>
        </div>
    );
}

export { DataTable };
