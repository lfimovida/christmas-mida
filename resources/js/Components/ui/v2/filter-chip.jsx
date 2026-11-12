// LF-100773: Filter Chip from the 2.0 kit (Figma «Design System · Componentes»,
// Ações e campos, node 703-1118). A filter with a menu, for table headers
// (Produto, Origem, Responsável) and wherever a Segmented Control would need
// more than 5 options.
//
// - label: what is filtered («Produto»). The chip always shows the value too:
//   «Produto: Todos», «Produto: Crédito habitação».
// - options: [{ value, label }]. value: the chosen one; onChange(value) on pick.
// - allValue: the option that means «no filter» (default: the first option).
//   State Active (Figma) = value differs from allValue: dark capsule, so an
//   applied filter is never hidden. State Open = menu open (stronger border).
// - The menu is a Radix Popover (Esc / click outside close it, focus returns to
//   the chip). Inside, one button per option with aria-pressed; ↑/↓, Home/End
//   move between them. Picking closes the menu.
// - Tap target: 36 px high (the screen audit asks ≥ 32).
// Fazer: show the value in the label («Produto: todos»).
// Evitar: hiding applied filters; Active without a visible value.
// 2.0 tokens (design-tokens.js semantic: action-*, line-*, fg-*, surface-*).
// Radii rounded-full (chip) and rounded-2xl (menu).
import { useRef, useState } from "react";
import * as Popover from "@radix-ui/react-popover";
import { Check, ChevronDown } from "lucide-react";
import { cn } from "@/lib/utils";

export function filterOptions(options) {
    return (Array.isArray(options) ? options : []).filter((o) => o && o.value !== undefined && o.value !== null);
}

export function filterState({ value, options, allValue }) {
    const list = filterOptions(options);
    const all = allValue !== undefined ? allValue : list[0]?.value;
    const current = list.find((o) => o.value === value) ?? list.find((o) => o.value === all) ?? null;
    return { list, all, current, active: current !== null && current.value !== all };
}

// Index focus moves to for a key in the menu, or null when the key does nothing.
export function menuKeyIndex(key, index, count) {
    if (count <= 0) return null;
    if (key === "ArrowDown") return (index + 1) % count;
    if (key === "ArrowUp") return (index - 1 + count) % count;
    if (key === "Home") return 0;
    if (key === "End") return count - 1;
    return null;
}

export default function FilterChip({ label, value, options, allValue, onChange, className, ...props }) {
    const [open, setOpen] = useState(false);
    const itemsRef = useRef([]);
    const { list, current, active } = filterState({ value, options, allValue });
    const shown = current?.label ?? "—";

    const onKeyDown = (e) => {
        const i = itemsRef.current.indexOf(document.activeElement);
        const next = menuKeyIndex(e.key, i < 0 ? 0 : i, list.length);
        if (next === null) return;
        e.preventDefault();
        itemsRef.current[next]?.focus();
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
                        active
                            ? "border-action-selected bg-action-selected text-fg-inverse"
                            : "border-line bg-surface-raised text-fg-primary hover:bg-surface-muted",
                        open && !active && "border-line-strong",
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
                    aria-label={label}
                    onOpenAutoFocus={(e) => {
                        e.preventDefault();
                        const i = Math.max(0, list.findIndex((o) => o.value === current?.value));
                        itemsRef.current[i]?.focus();
                    }}
                    onKeyDown={onKeyDown}
                    className="z-50 max-h-[min(20rem,var(--radix-popover-content-available-height))] min-w-48 max-w-[calc(100vw-2rem)] overflow-y-auto rounded-2xl border border-line-subtle bg-surface-raised p-1 shadow-lg"
                >
                    <ul role="list">
                        {list.map((o, i) => {
                            const selected = o.value === current?.value;
                            return (
                                <li key={String(o.value)}>
                                    <button
                                        type="button"
                                        ref={(el) => (itemsRef.current[i] = el)}
                                        aria-pressed={selected}
                                        onClick={() => {
                                            setOpen(false);
                                            if (!selected) onChange?.(o.value);
                                        }}
                                        className={cn(
                                            "flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-left text-sm text-fg-primary hover:bg-surface-muted",
                                            "focus-visible:outline-none focus-visible:bg-surface-muted focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-line-focus",
                                            selected && "font-semibold"
                                        )}
                                    >
                                        <span className="min-w-0 flex-1 break-words">{o.label}</span>
                                        {selected ? <Check aria-hidden="true" className="size-4 shrink-0" /> : null}
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}
