import { forwardRef, useId, useEffect, useRef, useState } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { cn } from "@/lib/utils";
import { fieldClass } from "@/lib/fieldStyles";

// Parse a permissive money string ("1.234,56", "1234,56", "1234.56", "1234")
// into a canonical "1234.56" with `.` as decimal separator. The last `,` or
// `.` in the string is treated as the decimal point; any earlier separators
// are dropped (thousands).
function normalizeMoneyString(raw) {
    const trimmed = (raw ?? "").toString().trim();
    if (trimmed === "") return "";
    // Strip every non-digit, non-separator character first
    const cleaned = trimmed.replace(/[^0-9.,]/g, "");
    if (cleaned === "") return "";
    const lastComma = cleaned.lastIndexOf(",");
    const lastDot = cleaned.lastIndexOf(".");
    const decIdx = Math.max(lastComma, lastDot);
    if (decIdx < 0) {
        return cleaned;
    }
    const intPart = cleaned.slice(0, decIdx).replace(/[.,]/g, "");
    const fracPart = cleaned.slice(decIdx + 1).replace(/[.,]/g, "");
    return fracPart === "" ? intPart : `${intPart}.${fracPart}`;
}

// Convert a canonical "1234.56" coming from the parent back to the
// PT-friendly display form "1234,56". Used only when the parent sends a new
// `value` while the input isn't focused.
function toDisplayString(canonical) {
    const s = (canonical ?? "").toString();
    if (s === "") return "";
    return s.replace(".", ",");
}

export default forwardRef(function MonetaryInput(
    {
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        optional = false,
        disabled = null,
        value = "",
        onChange,
        onBlur,
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();
    // LF-100369 C1 — o título sai como <label htmlFor> e o erro fica ligado ao
    // campo (aria-describedby): sem isto o input não tinha nome acessível.
    const autoId = useId();
    const fieldId = props.id ?? autoId;
    const errorId = `${fieldId}-error`;

    // Local "as-typed" state so we never rewrite what the user is typing.
    // Synchronised with the parent's `value` only when the input isn't focused
    // — this is what lets the user type `12,0` and actually see `12,0` while
    // still emitting `12.0` upstream on blur.
    const [draft, setDraft] = useState(() => toDisplayString(value));
    const focused = useRef(false);

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    useEffect(() => {
        if (!focused.current) {
            setDraft(toDisplayString(value));
        }
    }, [value]);

    const handleChange = (e) => {
        const v = e.target.value;
        // Only allow digit/comma/dot characters in the field. Reject anything
        // else by simply not propagating the change — the input element keeps
        // its previous controlled value.
        if (v !== "" && !/^[0-9.,]+$/.test(v)) {
            return;
        }
        // Pass through verbatim — no normalisation while typing. This is
        // what kills the "comma rewrites the field and the next keystroke
        // gets eaten" class of bugs (notably reported on macOS).
        setDraft(v);
        // LF-1589 — push the canonical value upstream on every keystroke, not
        // only on blur. Enter submits the form BEFORE the input blurs, so a
        // blur-only push sent the field empty (Tab worked, Enter lost it).
        // The draft stays as typed; the focused guard on the `value` effect
        // keeps the parent's echo from rewriting it.
        const canonical = normalizeMoneyString(v);
        if (canonical !== (value ?? "").toString()) {
            onChange({ target: { value: canonical } });
        }
    };

    const handleFocus = (e) => {
        focused.current = true;
        if (props.onFocus) props.onFocus(e);
    };

    const handleBlur = (e) => {
        focused.current = false;
        const canonical = normalizeMoneyString(draft);
        // Reflect the canonical form locally so the field shows e.g. "1234,56"
        // instead of "1.234,56" once the user leaves it.
        setDraft(toDisplayString(canonical));
        // Forward the canonical "1234.56" upstream so the existing form
        // contract (dot-separated decimal) is preserved end-to-end.
        if (canonical !== (value ?? "").toString()) {
            onChange({ target: { value: canonical } });
        }
        if (onBlur) onBlur(e);
    };

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                htmlFor={fieldId}
                errorId={errorId}
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                disabled={disabled}
            />

            <input
                {...props}
                id={fieldId}
                aria-invalid={errorMessage ? true : props["aria-invalid"]}
                aria-describedby={errorMessage ? errorId : props["aria-describedby"]}
                type="text"
                inputMode="decimal"
                ref={input}
                className={cn(fieldClass({ size: "lg", invalid: !!errorMessage }), "mt-1", className)}
                value={draft}
                onChange={handleChange}
                onFocus={handleFocus}
                onBlur={handleBlur}
                disabled={disabled}
            />
        </div>
    );
});
