import { forwardRef, useEffect, useRef } from "react";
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
        onChange,
        value = "",
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();
    const finalIconColor = errorMessage ? "text-red-500" : iconColor;

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    const handleInputChange = (e) => {
        let inputValue = e.target.value;

        // Allow only numbers, comma, and period (for decimal separator)
        inputValue = inputValue.replace(/[^0-9,.]/g, "");

        // Normalize period to comma for consistent handling (Portuguese format)
        inputValue = inputValue.replace(".", ",");

        // Ensure only one comma for decimals
        if (inputValue.includes(",")) {
            let parts = inputValue.split(",");
            if (parts.length > 2) {
                inputValue = parts[0] + "," + parts.slice(1).join("");
            }
        }

        // Convert comma to dot for backend (standard decimal format)
        const backendValue = inputValue.replace(",", ".");

        onChange && onChange({ target: { name: props.name, value: backendValue } });
    };

    // Convert backend value (dot) to display value (comma) for display
    const displayValue = value ? value.toString().replace(".", ",") : "";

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
                        disabled={disabled}
                    />
                </div>
            </div>
        </div>
    );
});
