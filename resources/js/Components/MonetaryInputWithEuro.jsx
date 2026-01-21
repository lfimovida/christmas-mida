import { forwardRef, useEffect, useRef, useState } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { FaEuroSign } from "react-icons/fa";

export default forwardRef(function MonetaryInputWithEuro(
    {
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        optional = false,
        disabled = null,
        titleColor = 'text-primary',
        iconColor = 'text-accent',
        onChange, // Parent function to handle final value
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();
    const finalIconColor = errorMessage ? "text-red-500" : iconColor;
    const [displayValue, setDisplayValue] = useState("");
    const [isFocusedState, setIsFocusedState] = useState(false);

    // Format value for display (dot to comma)
    const formatForDisplay = (value) => {
        if (!value) return "";
        const numValue = typeof value === 'string' ? parseFloat(value.replace(/\./g, "").replace(",", ".")) : value;
        if (isNaN(numValue)) return "";
        return numValue.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 4 });
    };

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    // Sync with external value prop
    // Only sync when input is not focused to avoid interfering with user typing
    useEffect(() => {
        if (!isFocusedState) {
            if (props.value !== undefined && props.value !== null && props.value !== '') {
                const formatted = formatForDisplay(props.value);
                setDisplayValue(formatted);
            } else {
                setDisplayValue("");
            }
        }
    }, [props.value, isFocusedState]);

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
                value = parts[0] + "," + parts.slice(1).join(""); // Keep only first comma
            }
        }

        // Update display with localized format
        setDisplayValue(value);

        // Update value immediately (same behavior as MonetaryInput)
        // Convert to backend format for immediate update
        if (!value || value.trim() === '') {
            onChange && onChange({ target: { name: props.name, value: "" } }); // Send empty value immediately
        } else {
            // Send raw value immediately (will be formatted on blur)
            const backendValue = formatForBackend(value);
            onChange && onChange({ target: { name: props.name, value: backendValue } }); // Send backend format immediately
        }
    };

    // Convert value when losing focus (format for display)
    const handleBlur = () => {
        setIsFocusedState(false);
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

    const handleFocus = () => {
        setIsFocusedState(true);
    };

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                disabled={disabled}
                titleColor={titleColor}
            />
            <div
                className={
                    "focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : "border-none focus:border-none focus:ring-0 ") +
                    " " +
                    className
                }
            >
                <div className="inline-flex items-center justify-center">
                    <FaEuroSign className={"ml-3 " + finalIconColor} />
                    <input
                        {...props}
                        type="text"
                        step="0.0001"
                        min="0"
                        ref={input}
                        className="border-none bg-transparent focus:ring-0 outline-none"
                        value={displayValue}
                        onChange={handleInputChange}
                        onFocus={handleFocus}
                        onBlur={handleBlur}
                        disabled={disabled}
                    />
                </div>
            </div>
        </div>
    );
});
