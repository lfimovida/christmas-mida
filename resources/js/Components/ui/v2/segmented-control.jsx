// LF-100757: Segment + Segmented Control from the 2.0 kit (Figma «Design
// System · Componentes», Ações e campos, node 703-1118). Filters by state with
// counts («Todas 9 · Novas 2 …»), sub-sections in a card header («Crédito /
// Imobiliária») and simple choices («Dia / Semana / Mês»).
//
// - options: [{ value, label, count? }]. At most 5 (Figma: above that, use a
//   Filter Chip with a menu); more still render, with a console warning in dev.
// - Exactly one option selected (`value`); `onChange(value)` on pick.
// - size: "M" (card headers, 36 px) | "S" (inside forms, 32 px: never below
//   the 32 px tap target the screen audit asks for).
// - Selected = dark capsule, so it never competes with the yellow primary
//   action. A segment is never a link to another page.
// - Accessibility: role="radiogroup" + role="radio"; one tab stop, arrow keys
//   (and Home/End) move the selection, like native radio buttons.
// - On a narrow screen the track scrolls sideways instead of overflowing the page.
//
// Colours use today's palette; once the 2.0 tokens (LF-100710, #987) are on
// main they move to the semantic names (bg/subtle, action/selected, bg/hover).
import { useRef } from "react";
import { cn } from "@/lib/utils";

export const SEGMENTED_MAX_OPTIONS = 5;

const SIZES = {
    M: { track: "p-0.5", seg: "min-h-9 px-3.5 text-sm font-semibold" },
    S: { track: "p-0.5", seg: "min-h-8 px-3 text-sm font-medium" },
};

// Index the selection moves to for a key, or null when the key does nothing.
// Wraps around at both ends, like native radio buttons.
export function nextSegmentIndex(current, key, total) {
    if (total < 1) return null;
    const from = current < 0 ? 0 : current;
    switch (key) {
        case "ArrowRight":
        case "ArrowDown":
            return (from + 1) % total;
        case "ArrowLeft":
        case "ArrowUp":
            return (from - 1 + total) % total;
        case "Home":
            return 0;
        case "End":
            return total - 1;
        default:
            return null;
    }
}

export default function SegmentedControl({ options = [], value, onChange, size = "M", label, className }) {
    const refs = useRef([]);
    const warned = useRef(false);
    const s = SIZES[size] ?? SIZES.M;
    // Compared as text: a value read from the URL («3») still matches 3.
    const same = (a, b) => a !== undefined && a !== null && String(a) === String(b);
    const selectedIndex = options.findIndex((o) => same(o.value, value));
    // One tab stop: the selected option, or the first when nothing matches.
    const tabStop = selectedIndex >= 0 ? selectedIndex : 0;

    if (options.length > SEGMENTED_MAX_OPTIONS && import.meta.env?.DEV && !warned.current) {
        warned.current = true;
        console.warn(`SegmentedControl: ${options.length} options; above ${SEGMENTED_MAX_OPTIONS} use a Filter Chip with a menu.`);
    }

    const pick = (i) => {
        const opt = options[i];
        if (!opt) return;
        if (!same(opt.value, value)) onChange?.(opt.value);
        refs.current[i]?.focus?.();
    };

    const onKeyDown = (e) => {
        // Move from the option that has focus: if the parent updates `value`
        // late (an Inertia visit) or not at all, two presses still go two steps.
        const focused = refs.current.indexOf(e.target);
        const from = focused >= 0 ? focused : selectedIndex;
        const next = nextSegmentIndex(from, e.key, options.length);
        if (next === null) return;
        e.preventDefault();
        pick(next);
    };

    // The scroll lives on an outer box with 4 px of room (p-1, cancelled by
    // -m-1): an overflow box clips what sits outside it, and the focus ring
    // reaches 4 px past each segment.
    return (
        <div className={cn("-m-1 inline-block max-w-full overflow-x-auto p-1 align-middle", className)}>
        <div
            role="radiogroup"
            aria-label={label}
            onKeyDown={onKeyDown}
            className={cn("inline-flex items-center gap-0.5 rounded-full bg-neutral-50", s.track)}
        >
            {options.map((opt, i) => {
                const selected = i === selectedIndex;
                return (
                    <button
                        key={opt.value}
                        ref={(el) => (refs.current[i] = el)}
                        type="button"
                        role="radio"
                        aria-checked={selected}
                        tabIndex={i === tabStop ? 0 : -1}
                        onClick={() => pick(i)}
                        className={cn(
                            "inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full transition-colors motion-reduce:transition-none",
                            "focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800 focus-visible:ring-offset-2",
                            s.seg,
                            selected ? "bg-neutral-900 text-white" : "text-neutral-900 hover:bg-neutral-100"
                        )}
                    >
                        {opt.label}
                        {opt.count !== undefined && opt.count !== null ? (
                            <span className={cn("tabular-nums font-medium", selected ? "text-white/70" : "text-neutral-600")}>
                                {opt.count}
                            </span>
                        ) : null}
                    </button>
                );
            })}
        </div>
        </div>
    );
}
