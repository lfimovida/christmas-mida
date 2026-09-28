import { forwardRef, useId, useState } from "react";

/**
 * A file input whose button and empty state are in pt-PT. The browser's own
 * control follows the browser's language («Choose File / No file chosen»),
 * so the native input stays hidden and a label is the button.
 *
 * `file` is optional: pass it when the parent keeps the chosen File (so a
 * reset after sending clears the name too); otherwise the name comes from
 * the last change.
 */
export default forwardRef(function FileInput({ id, file, onChange, disabled = false, className = "", buttonClassName = "", buttonLabel = "Escolher ficheiro", ...props }, ref) {
    const autoId = useId();
    const inputId = id || `file-${autoId}`;
    const [pickedName, setPickedName] = useState("");
    const name = file !== undefined ? (file?.name || "") : pickedName;

    return (
        <div className={`flex flex-wrap items-center gap-x-3 gap-y-2 min-w-0 ${className}`}>
            <input
                {...props}
                ref={ref}
                id={inputId}
                type="file"
                disabled={disabled}
                className="sr-only peer"
                onChange={(e) => {
                    setPickedName(e.target.files?.[0]?.name || "");
                    onChange?.(e);
                }}
            />
            <label
                htmlFor={inputId}
                className={`inline-flex items-center justify-center rounded-full px-5 py-2 text-sm font-bold peer-focus-visible:ring-2 peer-focus-visible:ring-offset-2 peer-focus-visible:ring-accent ${disabled ? "opacity-50 cursor-not-allowed" : "cursor-pointer"} ${buttonClassName || "bg-accent text-white hover:bg-accent-hover"}`}
            >
                {buttonLabel}
            </label>
            <span className={`min-w-0 break-all text-sm ${name ? "text-gray-800" : "text-gray-500"}`}>
                {name || "Nenhum ficheiro escolhido"}
            </span>
        </div>
    );
});
