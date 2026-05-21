import { forwardRef, useEffect, useRef } from "react";
import InputError from "./InputError";
import TitleWithErrorInput from "./TitleWithErrorInput";

export default forwardRef(function NumberInput(
    {
        type = "text", // Keep as "text" to control allowed characters
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        titleColor = "text-primary",
        optional = false,
        errorPositionBottom = false,
        disabled = false,
        allowNegative = false,
        noUppercase = false,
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

    const handleInputChange = (e) => {
        const newValue = e.target.value;
        // Allow digits, negative sign at start, and decimal point
        // Check if this is a coordinate field (allows negative numbers)
        
        let regex;
        if (allowNegative) {
            // Allow negative numbers: optional minus sign, digits, optional decimal point and digits
            regex = /^-?\d*\.?\d*$/;
        } else {
            // Allow only positive digits
            regex = /^\d*\.?\d*$/;
        }
        
        if (regex.test(newValue) || newValue === '' || newValue === '-') {
            // If min and max are specified, validate the value
            if (props.min !== undefined && props.max !== undefined && newValue !== '' && newValue !== '-') {
                const numValue = parseFloat(newValue);
                if (!isNaN(numValue)) {
                    // Clamp value to min/max range
                    if (numValue < props.min) {
                        e.target.value = props.min.toString();
                    } else if (numValue > props.max) {
                        e.target.value = props.max.toString();
                    }
                }
            }
            props.onChange && props.onChange(e);
        }
    };

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                titleColor={titleColor}
                hideError={errorPositionBottom}
                disabled={disabled}
                noUppercase={noUppercase}
            />
            <input
                {...props}
                type={type}
                className={
                    "focus:ring-0 rounded-3xl min-h-[3rem] h-12 mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                        : className.includes('border')
                            ? "focus:ring-0 "
                            : "border-none focus:border-none focus:ring-0 ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ") +
                    " " +
                    className
                }
                ref={input}
                onChange={handleInputChange}
                disabled={disabled}
            />

            {errorPositionBottom &&
                <InputError message={errorMessage} />
            }
        </div>
    );
});
