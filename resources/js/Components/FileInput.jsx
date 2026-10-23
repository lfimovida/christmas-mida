import { forwardRef, useEffect, useId, useImperativeHandle, useRef, useState } from "react";

/**
 * A file input whose button and empty state are in pt-PT. The browser's own
 * control follows the browser's language («Choose File / No file chosen»),
 * and a screen reader announces that value too — so the native input is
 * hidden from sight and from assistive technology, and our button is the
 * focusable control that opens it.
 *
 * `file` is optional: pass it when the parent keeps the chosen File (so a
 * reset after sending clears the name too); otherwise the name comes from
 * the last change.
 */
export default forwardRef(function FileInput({ id, file, onChange, disabled = false, className = "", buttonClassName = "", buttonLabel = "Escolher ficheiro", ...props }, ref) {
    const autoId = useId();
    const inputId = id || `file-${autoId}`;
    const nameId = `${inputId}-name`;
    const inputRef = useRef(null);
    useImperativeHandle(ref, () => inputRef.current);
    const [pickedName, setPickedName] = useState("");
    const name = file !== undefined ? (file?.name || "") : pickedName;
    // The page cleared its file (sent, or reset): empty the native input too,
    // so picking the same file again still fires a change.
    useEffect(() => {
        if (file === null && inputRef.current) inputRef.current.value = "";
    }, [file]);

    const open = () => { if (!disabled) inputRef.current?.click(); };

    return (
        <div className={`flex flex-wrap items-center gap-x-3 gap-y-2 min-w-0 ${className}`}>
            <input
                {...props}
                ref={inputRef}
                id={inputId}
                type="file"
                disabled={disabled}
                tabIndex={-1}
                aria-hidden="true"
                className="sr-only"
                onChange={(e) => {
                    setPickedName(e.target.files?.[0]?.name || "");
                    onChange?.(e);
                }}
            />
            <button
                type="button"
                onClick={open}
                disabled={disabled}
                aria-describedby={nameId}
                className={`inline-flex items-center justify-center rounded-full px-5 py-2 text-sm font-bold focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-accent disabled:opacity-50 disabled:cursor-not-allowed ${buttonClassName || "bg-accent text-white hover:bg-accent-hover"}`}
            >
                {buttonLabel}
            </button>
            <span id={nameId} className={`min-w-0 break-all text-sm ${name ? "text-neutral-900" : "text-neutral-600"}`}>
                {name || "Nenhum ficheiro escolhido"}
            </span>
        </div>
    );
});
