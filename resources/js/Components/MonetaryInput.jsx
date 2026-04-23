import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";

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
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    const handleChange = (e) => {
        const inputValue = e.target.value;
        // Allow only digits, dots, and commas
        const filtered = inputValue.replace(/[^0-9.,]/g, "");
        // Convert comma to dot for consistency
        const normalized = filtered.replace(",", ".");
        // Ensure only one decimal point
        const parts = normalized.split(".");
        const sanitized = parts.length > 2
            ? parts[0] + "." + parts.slice(1).join("")
            : normalized;

        onChange({ target: { value: sanitized } });
    };

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                disabled={disabled}
            />

            <input
                {...props}
                type="text"
                inputMode="decimal"
                ref={input}
                className={
                    "focus:ring-0 rounded-3xl min-h-[3rem] h-12 mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : "border-none focus:border-none focus:ring-0 ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ") +
                    " " +
                    className
                }
                value={value}
                onChange={handleChange}
                disabled={disabled}
            />
        </div>
    );
});
