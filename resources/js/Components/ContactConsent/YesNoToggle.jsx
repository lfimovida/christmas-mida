import { useRef } from "react";

const OPTIONS = [
    { value: true, label: "Sim" },
    { value: false, label: "Não" },
];

/**
 * LF-1773 — a required Sim/Não answer, with nothing pre-selected unless the
 * caller passes a value. A real radio group: one tab stop, arrows move and
 * select (WAI-ARIA radio pattern), Space/Enter select.
 *
 * value: true | false | null
 */
export default function YesNoToggle({ value, onChange, labelledBy, invalid = false, disabled = false, describedBy }) {
    const refs = useRef([]);
    // The tab stop is the selected option, or the first one when unanswered.
    const focusIndex = value === false ? 1 : 0;

    const onKeyDown = (event, index) => {
        if (!["ArrowLeft", "ArrowRight", "ArrowUp", "ArrowDown"].includes(event.key)) {
            return;
        }
        event.preventDefault();
        const next = index === 0 ? 1 : 0;
        refs.current[next]?.focus();
        onChange(OPTIONS[next].value);
    };

    return (
        <div
            role="radiogroup"
            aria-labelledby={labelledBy}
            aria-describedby={describedBy}
            aria-invalid={invalid || undefined}
            className={`inline-flex shrink-0 gap-0.5 self-start rounded-full bg-surface-raised p-[3px] ring-1 ring-inset ${
                invalid ? "ring-2 ring-fg-danger" : "ring-line"
            }`}
        >
            {OPTIONS.map((option, index) => {
                const selected = value === option.value;
                return (
                    <button
                        key={option.label}
                        ref={(el) => (refs.current[index] = el)}
                        type="button"
                        role="radio"
                        aria-checked={selected}
                        tabIndex={index === focusIndex ? 0 : -1}
                        disabled={disabled}
                        onClick={() => onChange(option.value)}
                        onKeyDown={(event) => onKeyDown(event, index)}
                        className={`min-h-[44px] min-w-[76px] rounded-full px-5 text-sm font-bold transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fg-primary disabled:cursor-not-allowed disabled:opacity-50 ${
                            selected
                                ? option.value
                                    ? "bg-fg-positive text-white"
                                    : "bg-surface-inverse text-fg-inverse"
                                : "text-fg-secondary hover:bg-surface-muted"
                        }`}
                    >
                        {option.label}
                    </button>
                );
            })}
        </div>
    );
}
