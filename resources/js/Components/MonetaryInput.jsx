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

    // Initialize display value when value prop changes (from external source, not from typing)
    useEffect(() => {
        // Only update if the value is different from what we're displaying
        // This prevents interference while user is typing
        if (value && value !== "") {
            const numValue = parseFloat(value);
            if (!isNaN(numValue)) {
                // Convert backend format to display format
                const formatted = formatForDisplay(value);
                setDisplayValue(formatted);
            }
        } else if (value === "") {
            // Clear display if value is cleared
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

        // Update display value immediately (same behavior as NumberInput)
        setDisplayValue(value);

        // Update value immediately (same behavior as NumberInput)
        // Convert to backend format for immediate update
        if (!value || value.trim() === '') {
            onChange && onChange({ target: { value: "" } }); // Send empty value immediately
        } else {
            // Send raw value immediately (will be formatted on blur)
            const backendValue = formatForBackend(value);
            onChange && onChange({ target: { value: backendValue } }); // Send backend format immediately
        }
    };

    const handleBlur = () => {
        if (displayValue && displayValue.trim() !== '') {
            const backendValue = formatForBackend(displayValue);
            // Format for display
            setDisplayValue(formatForDisplay(backendValue));
            // Value was already updated in onChange, so no need to call onChange again
        } else {
            // Clear value when field is empty
            setDisplayValue("");
            // Value was already updated in onChange, so no need to call onChange again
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
                    "focus:ring-0 rounded-3xl min-h-[3rem] h-12 mt-1 block w-full bg-primary-light text-black " +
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
