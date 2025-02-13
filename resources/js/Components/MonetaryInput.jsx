import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { FaEuroSign } from "react-icons/fa";

export default forwardRef(function MonetaryInput(
    {
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        optional = false,
        hideEuroIcon = null,
        disabled = null,
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();
    const iconColor = errorMessage ? "text-red-500" : "text-lf-blue";

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    const handleInputChange = (e) => {
        // Ensure the value is numeric and has at most 4 decimal places
        // Allow only valid decimal numbers with up to 4 decimals
        if (/^\d*(\.\d{0,4})?$/.test(e.target.value)) {
            props.onChange && props.onChange(e);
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
            <div
                className={
                    "focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-lf-light-gray text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                        : "border-none focus:border-none focus:ring-0 ") +
                    " " +
                    className
                }
            >
                <div className="inline-flex items-center justify-center">
                    {!hideEuroIcon && (
                        <FaEuroSign className={"ml-3 " + iconColor} />
                    )}
                    <input
                        {...props}
                        type="text"
                        step="0.0001"
                        min="0"
                        ref={input}
                        className="border-none focus:ring-0 bg-lf-light-gray rounded-3xl"
                        onChange={handleInputChange}
                        disabled={disabled}
                    />
                </div>
            </div>
        </div>
    );
});
