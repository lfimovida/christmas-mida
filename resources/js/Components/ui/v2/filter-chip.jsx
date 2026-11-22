// LF-100773: Filter Chip from the 2.0 kit (Figma «Design System · Componentes»,
// Ações e campos, node 703-1118). A filter with a menu, for table headers
// (Produto, Origem, Responsável) and wherever a Segmented Control would need
// more than 5 options.
//
// - label: what is filtered («Produto»). The chip always shows the value too:
//   «Produto: Todos», «Produto: Crédito habitação».
// - options: [{ value, label }]. value: the chosen one; onChange(value) on pick
//   (not when the chosen one is picked again). Values match as strings, so «2»
//   from the URL finds option 2.
// - allValue: the option that means «no filter» (default: the first option).
//   State Active (Figma) = value differs from allValue: dark capsule, so an
//   applied filter is never hidden. A value that matches no option still counts
//   as applied and is shown as it is. Without a value: the allValue option.
//   State Open = menu open (stronger border; a ring when also Active).
// - The menu is a Radix Popover (Esc / click outside close it, focus returns to
//   the chip) holding a single-select listbox: options with aria-selected,
//   focus starts on the chosen one, ↑/↓ wrap, Home/End, Enter/Space or click
//   pick and close.
// - Tap target: chip 36 px high (the screen audit asks ≥ 32), options 44 px.
// Fazer: show the value in the label («Produto: todos»).
// Evitar: hiding applied filters; Active without a visible value.
// 2.0 tokens (design-tokens.js semantic: action-*, line-*, fg-*, surface-*).
// Radii rounded-full (chip), rounded-2xl (menu), rounded-lg (options).
import { useRef, useState } from "react";
import * as Popover from "@radix-ui/react-popover";
import { Check, ChevronDown } from "lucide-react";
import { cn } from "@/lib/utils";

const isNil = (v) => v === undefined || v === null;
// «no value chosen»: nil or "" (unless an option has value "", found first)
const isBlank = (v) => isNil(v) || v === "";
const same = (a, b) => !isNil(a) && !isNil(b) && String(a) === String(b);

export function filterOptions(options) {
    return (Array.isArray(options) ? options : []).filter((o) => o && !isNil(o.value));
}

export function filterState({ value, options, allValue }) {
    const list = filterOptions(options);
    const all = !isNil(allValue) ? allValue : list[0]?.value;
    const found = list.find((o) => same(o.value, value));
    if (found) return { list, all, current: found, active: !same(found.value, all) };
    if (!isBlank(value) && !same(value, all)) {
        // applied, but no option for it: still Active, shown as it is
        return { list, all, current: { value, label: String(value) }, active: true, unknown: true };
    }
    const fallback = list.find((o) => same(o.value, all)) ?? null;
    return { list, all, current: fallback, active: false };
}

// Option focused when the menu opens: the chosen one, else the first.
export function initialFocusIndex(list, current) {
    return Math.max(0, (Array.isArray(list) ? list : []).findIndex((o) => same(o.value, current?.value)));
}

// Index focus moves to for a key in the menu, or null when the key does nothing.
// index -1 = no option focused yet (ArrowDown then goes to the first).
export function menuKeyIndex(key, index, count) {
    if (count <= 0) return null;
    if (key === "ArrowDown") return (index + 1 + count) % count;
    if (key === "ArrowUp") return index < 0 ? count - 1 : (index - 1 + count) % count;
    if (key === "Home") return 0;
    if (key === "End") return count - 1;
    return null;
}

// What a pick does: always close; change only when another option was picked.
export function pickResult(option, current) {
    return { close: true, change: !same(option?.value, current?.value) };
}

// Chip colours per state (Figma Default | Active | Open).
export function chipStateClass({ active, open }) {
    return cn(
        active
            ? "border-action-selected bg-action-selected text-fg-inverse"
            : "border-line bg-surface-raised text-fg-primary hover:bg-surface-muted",
        open && (active ? "ring-2 ring-line-strong ring-offset-2" : "border-line-strong")
    );
}

// The listbox inside the menu. Exported so the markup can be tested without a portal.
export function FilterMenuList({ label, list, current, onPick, itemsRef }) {
    const refs = itemsRef ?? { current: [] };
    const onKeyDown = (e) => {
        const i = refs.current.indexOf(typeof document !== "undefined" ? document.activeElement : null);
        if ((e.key === "Enter" || e.key === " ") && i >= 0) {
            e.preventDefault();
            onPick(list[i]);
            return;
        }
        const next = menuKeyIndex(e.key, i, list.length);
        if (next === null) return;
        e.preventDefault();
        refs.current[next]?.focus();
    };
    const selIndex = list.findIndex((o) => same(o.value, current?.value));
    return (
        <ul role="listbox" aria-label={label} onKeyDown={onKeyDown}>
            {list.map((o, i) => {
                const selected = i === selIndex;
                return (
                    <li
                        key={`${i}:${String(o.value)}`}
                        ref={(el) => (refs.current[i] = el)}
                        role="option"
                        aria-selected={selected}
                        tabIndex={selected || (selIndex < 0 && i === 0) ? 0 : -1}
                        onClick={() => onPick(o)}
                        className={cn(
                            "flex min-h-11 w-full cursor-pointer items-center gap-2 rounded-lg px-3 text-left text-sm text-fg-primary hover:bg-surface-muted",
                            "focus-visible:outline-none focus-visible:bg-surface-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-line-focus",
                            selected && "font-semibold"
                        )}
                    >
                        <span className="min-w-0 flex-1 break-words py-2">{o.label}</span>
                        {selected ? <Check aria-hidden="true" className="size-4 shrink-0" /> : null}
                    </li>
                );
            })}
        </ul>
    );
}

export default function FilterChip({ label, value, options, allValue, onChange, className, ...props }) {
    const [open, setOpen] = useState(false);
    const itemsRef = useRef([]);
    const { list, current, active } = filterState({ value, options, allValue });
    const shown = current?.label ?? "—";

    const onPick = (o) => {
        const r = pickResult(o, current);
        if (r.close) setOpen(false);
        if (r.change) onChange?.(o.value);
    };

    return (
        <Popover.Root open={open} onOpenChange={setOpen}>
            <Popover.Trigger asChild>
                <button
                    type="button"
                    {...props}
                    data-filter-chip={open ? "open" : active ? "active" : "default"}
                    className={cn(
                        "inline-flex min-h-9 max-w-full items-center gap-1.5 rounded-full border px-3.5 text-sm font-medium transition-colors duration-150 motion-reduce:transition-none",
                        "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-line-focus focus-visible:ring-offset-2",
                        chipStateClass({ active, open }),
                        className
                    )}
                >
                    <span className="truncate">
                        {label}: <span className={active ? "font-semibold" : undefined}>{shown}</span>
                    </span>
                    <ChevronDown aria-hidden="true" className={cn("size-4 shrink-0 transition-transform motion-reduce:transition-none", open && "rotate-180")} />
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content
                    align="start"
                    sideOffset={6}
                    collisionPadding={16}
                    aria-label={`Filtrar: ${label}`}
                    onOpenAutoFocus={(e) => {
                        e.preventDefault();
                        itemsRef.current[initialFocusIndex(list, current)]?.focus();
                    }}
                    className="z-50 max-h-[min(20rem,var(--radix-popover-content-available-height))] min-w-48 max-w-[calc(100vw-2rem)] overflow-y-auto sm:max-w-sm rounded-2xl border border-line-subtle bg-surface-raised p-1 shadow-lg"
                >
                    <FilterMenuList label={label} list={list} current={current} onPick={onPick} itemsRef={itemsRef} />
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
