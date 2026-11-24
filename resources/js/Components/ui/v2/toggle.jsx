// LF-100774: Toggle from the 2.0 kit (Figma «Design System · Componentes»,
// Ações e campos, node 703-1118). An on/off switch for settings that apply at
// once (notificações, lembretes automáticos, «O que a Mida pode marcar»).
//
// - checked + onCheckedChange(next): controlled (checked={null} counts as off,
//   not as uncontrolled). Without checked it starts at defaultChecked and keeps
//   its own state.
// - label (optional): the setting's name, shown left of the switch; clicking
//   the name toggles too (a <label htmlFor>). description: a second, smaller
//   line under the name (only shown with a label).
//   Without label pass aria-label (or aria-labelledby): a switch needs a name.
// - Native <button role="switch" aria-checked>: Space and Enter toggle, no new
//   dependency. disabled: not focusable, 40 % opacity.
// - Look (Figma On = false | true): track 44×24 rounded-full, off bg/hover,
//   on action/selected; knob 20 px bg/surface-raised. Tap target 44 px high
//   (an invisible ::before), so the track stays the Figma size.
// Fazer: apply at once and confirm with a Toast.
// Evitar: toggles in forms that need «Guardar» (use a Checkbox there).
// 2.0 tokens (design-tokens.js semantic: action-*, surface-*, fg-*, line-*).
import { forwardRef, useId, useState } from "react";
import { cn } from "@/lib/utils";

// Track + knob classes for a state (Figma On = false | true).
export function toggleTrackClass(checked) {
    return checked ? "bg-action-selected" : "bg-surface-hover";
}
export function toggleKnobClass(checked) {
    return checked ? "translate-x-5" : "translate-x-0";
}

// What a click does: the next value, or null when nothing should happen.
export function toggleNext(checked, disabled) {
    return disabled ? null : !checked;
}

const Toggle = forwardRef(function Toggle(
    { checked, defaultChecked = false, onCheckedChange, disabled = false, label, description, id, className, onClick, ...props },
    ref
) {
    const autoId = useId();
    const switchId = id ?? `toggle-${autoId}`;
    const descId = label && description ? `${switchId}-desc` : undefined;
    const controlled = checked !== undefined;
    const [own, setOwn] = useState(!!defaultChecked);
    const on = controlled ? !!checked : own;

    const handleClick = (event) => {
        onClick?.(event);
        if (event.defaultPrevented) return;
        const next = toggleNext(on, disabled);
        if (next === null) return;
        if (!controlled) setOwn(next);
        onCheckedChange?.(next);
    };

    const sw = (
        <button
            ref={ref}
            type="button"
            role="switch"
            id={switchId}
            aria-checked={on}
            aria-describedby={descId}
            data-state={on ? "on" : "off"}
            disabled={disabled}
            onClick={handleClick}
            className={cn(
                "relative inline-flex h-6 w-11 shrink-0 items-center rounded-full p-0.5 transition-colors",
                "before:absolute before:inset-x-0 before:-inset-y-2.5 before:content-['']",
                "focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-line-focus focus-visible:ring-offset-2",
                "disabled:cursor-not-allowed disabled:opacity-40",
                toggleTrackClass(on),
                !label && className
            )}
            {...props}
        >
            <span
                aria-hidden="true"
                className={cn(
                    "pointer-events-none block size-5 rounded-full bg-surface-raised shadow-sm transition-transform",
                    toggleKnobClass(on)
                )}
            />
        </button>
    );

    if (!label) return sw;

    return (
        <div className={cn("flex min-h-11 items-center justify-between gap-4", className)}>
            <span className="min-w-0">
                <label
                    htmlFor={switchId}
                    className={cn("block text-sm font-medium text-fg-primary", disabled ? "cursor-not-allowed opacity-40" : "cursor-pointer")}
                >
                    {label}
                </label>
                {description && (
                    <span id={descId} className={cn("block text-xs text-fg-secondary", disabled && "opacity-40")}>
                        {description}
                    </span>
                )}
            </span>
            {sw}
        </div>
    );
});

export default Toggle;
export { Toggle };
