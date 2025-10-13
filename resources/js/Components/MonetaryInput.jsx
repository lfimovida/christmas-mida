import { forwardRef, useEffect, useRef, useState } from "react";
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
        onChange, // Parent function to handle final value
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();
    const [displayValue, setDisplayValue] = useState("");

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    // Initialize display value when value prop changes
    useEffect(() => {
        if (value && value !== "") {
            setDisplayValue(formatForDisplay(value));
        } else {
            setDisplayValue("");
        }
    }, [value]);

    // Format value for display (dot to comma)
    const formatForDisplay = (value) => {
        if (!value) return "";
        return parseFloat(value).toLocaleString("de-DE", {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        });
    };

    // Convert to programmatic format before submission
    const formatForBackend = (value) => {
        return value.replace(/\./g, "").replace(",", ".");
    };

    const handleInputChange = (e) => {
        let value = e.target.value;

        // Allow only numbers, commas, and dots
        value = value.replace(/[^0-9,.]/g, "");

        // Ensure only one comma for decimals
        if (value.includes(",")) {
            let parts = value.split(",");
            if (parts.length > 2) {
                value = parts[0] + "," + parts.slice(1).join("");
            }
        }

        setDisplayValue(value);
    };

    const handleBlur = () => {
        if (displayValue) {
            const backendValue = formatForBackend(displayValue);
            setDisplayValue(formatForDisplay(backendValue));
            onChange && onChange({ target: { value: backendValue } }); // Send backend format
        }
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
                step="0.0001"
                min="0"
                ref={input}
                className={
                    "focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-lf-light-gray text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : "border-none focus:border-none focus:ring-0 ") +
                    (disabled ? " opacity-50 " : " ") +
                    " " +
                    className
                }
                value={displayValue}
                onChange={handleInputChange}
                onBlur={handleBlur}
                disabled={disabled}
            />
        </div>
    );
});
