// LF-100774: Radio from the 2.0 kit (Figma «Design System · Componentes»,
// Ações e campos, node 703-1118). Single choice in a list (motivo de perda,
// perfil). For 2-3 short options use the Segmented Control instead.
//
// - options: [{ value, label, description?, disabled? }]. value + onValueChange
//   (value): controlled (value={null} = nothing chosen); without value it
//   starts at defaultValue. Values match as strings, so «2» from the URL finds
//   option 2: values must be unique as strings (1 and «1» are the same option).
//   onValueChange runs only when the choice changes.
// - The group needs a name: label (shown above, as the group's legend) or
//   aria-label / aria-labelledby.
// - WAI-ARIA radio group, native buttons, no new dependency: role="radiogroup",
//   each option role="radio" aria-checked. One Tab stop: the chosen option, or
//   the first enabled one when nothing is chosen. ↓/→ and ↑/← move to the
//   next/previous enabled option, wrap, and choose it; Space (the native
//   button click) chooses the focused one. Disabled options are skipped. disabled on the group: all off.
// - Look (Figma State = Off | On): circle 20 px rounded-full; Off = bg/surface-
//   raised with border/strong; On = action/selected with a bg/surface-raised
//   dot. Each option is a row ≥ 44 px high (tap target), label to the right.
// Fazer: 4 or more exclusive options in a list.
// Evitar: 2-3 short options (Segmented Control).
// 2.0 tokens (design-tokens.js semantic: action-*, surface-*, fg-*, line-*).
import { forwardRef, useId, useRef, useState } from "react";
import { cn } from "@/lib/utils";

const isNil = (v) => v === undefined || v === null;
const same = (a, b) => !isNil(a) && !isNil(b) && String(a) === String(b);

export function radioOptions(options) {
    return (Array.isArray(options) ? options : []).filter((o) => o && !isNil(o.value));
}

// Index of the option that holds the single Tab stop, or -1 when none can.
export function tabStopIndex(list, value, groupDisabled = false) {
    if (groupDisabled) return -1;
    const chosen = list.findIndex((o) => same(o.value, value) && !o.disabled);
    if (chosen >= 0) return chosen;
    return list.findIndex((o) => !o.disabled);
}

// Index focus (and the choice) moves to for a key, or null when the key does
// nothing here. Skips disabled options and wraps.
export function radioKeyIndex(key, index, list) {
    const step = key === "ArrowDown" || key === "ArrowRight" ? 1 : key === "ArrowUp" || key === "ArrowLeft" ? -1 : 0;
    if (!step) return null;
    const n = list.length;
    for (let i = 1; i <= n; i++) {
        const j = (((index + step * i) % n) + n) % n;
        if (!list[j].disabled) return j === index ? null : j;
    }
    return null;
}

// What choosing an option does: change only when it differs and is enabled.
export function chooseResult(option, value, groupDisabled = false) {
    return { change: !groupDisabled && !!option && !option.disabled && !same(option.value, value) };
}

// Everything a key press on option `index` does, without touching the DOM:
// { prevent, focus: index to focus or null, choose: option to choose or null }.
export function radioKeyAction(key, index, list, groupDisabled = false) {
    const none = { prevent: false, focus: null, choose: null };
    if (groupDisabled || !list[index]) return none;
    const next = radioKeyIndex(key, index, list);
    if (next === null) return none;
    return { prevent: true, focus: next, choose: list[next] };
}

// Circle classes per state (Figma State = Off | On).
export function radioDotClass(checked) {
    return checked ? "border-action-selected bg-action-selected" : "border-line-strong bg-surface-raised";
}

const RadioGroup = forwardRef(function RadioGroup(
    { options, value, defaultValue, onValueChange, label, disabled = false, className, ...props },
    ref
) {
    const autoId = useId();
    const labelId = label ? `radio-${autoId}-label` : undefined;
    const list = radioOptions(options);
    const controlled = value !== undefined;
    const [own, setOwn] = useState(defaultValue);
    const current = controlled ? value : own;
    const stop = tabStopIndex(list, current, disabled);
    const refs = useRef([]);

    const choose = (option) => {
        if (!chooseResult(option, current, disabled).change) return;
        if (!controlled) setOwn(option.value);
        onValueChange?.(option.value);
    };

    const onKeyDown = (event, index) => {
        const action = radioKeyAction(event.key, index, list, disabled);
        if (action.prevent) event.preventDefault();
        if (action.focus !== null) refs.current[action.focus]?.focus();
        if (action.choose) choose(action.choose);
    };

    return (
        <div
            ref={ref}
            role="radiogroup"
            aria-labelledby={labelId}
            aria-disabled={disabled || undefined}
            className={cn("flex flex-col", className)}
            {...props}
        >
            {label && (
                <span id={labelId} className="mb-1 text-sm font-medium text-fg-primary">
                    {label}
                </span>
            )}
            {list.map((option, index) => {
                const checked = same(option.value, current);
                const off = disabled || !!option.disabled;
                const nameId = `radio-${autoId}-${index}`;
                const descId = option.description ? `${nameId}-desc` : undefined;
                return (
                    <button
                        key={String(option.value)}
                        ref={(el) => (refs.current[index] = el)}
                        type="button"
                        role="radio"
                        aria-checked={checked}
                        aria-labelledby={nameId}
                        aria-describedby={descId}
                        data-state={checked ? "on" : "off"}
                        disabled={off}
                        tabIndex={index === stop ? 0 : -1}
                        onClick={() => choose(option)}
                        onKeyDown={(event) => onKeyDown(event, index)}
                        className={cn(
                            "group flex min-h-11 w-full items-center gap-3 rounded-lg px-2 py-2 text-left",
                            "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-line-focus",
                            off ? "cursor-not-allowed opacity-40" : "hover:bg-surface-muted"
                        )}
                    >
                        <span
                            aria-hidden="true"
                            className={cn(
                                "flex size-5 shrink-0 items-center justify-center rounded-full border-2 transition-colors",
                                radioDotClass(checked)
                            )}
                        >
                            {checked && <span className="block size-2 rounded-full bg-surface-raised" />}
                        </span>
                        <span className="min-w-0">
                            <span id={nameId} className="block text-sm text-fg-primary">{option.label}</span>
                            {option.description && (
                                <span id={descId} className="block text-xs text-fg-secondary">
                                    {option.description}
                                </span>
                            )}
                        </span>
                    </button>
                );
            })}
        </div>
    );
});

export default RadioGroup;
export { RadioGroup };
