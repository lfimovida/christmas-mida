import { forwardRef, useId, useEffect, useRef } from "react";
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
    // LF-100369 C1 — o título sai como <label htmlFor> e o erro fica ligado ao
    // campo (aria-describedby): sem isto o input não tinha nome acessível.
    const autoId = useId();
    const fieldId = props.id ?? autoId;
    const errorId = `${fieldId}-error`;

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
                htmlFor={fieldId}
                errorId={errorId}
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
                id={fieldId}
                aria-invalid={errorMessage ? true : props["aria-invalid"]}
                aria-describedby={errorMessage ? errorId : props["aria-describedby"]}
                // E3 — teclado numérico no telemóvel; type fica "text" para o filtro.
                inputMode={props.inputMode ?? "decimal"}
                type={type}
                className={
                    "rounded-3xl min-h-[3rem] h-12 mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-2 focus:ring-red-300 " // Keep red border on focus
                        : className.includes('border')
                            ? "focus:ring-2 focus:ring-accent "
                            : "border border-transparent focus:border-primary focus:ring-2 focus:ring-accent ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ") +
                    " " +
                    className
                }
                ref={input}
                onChange={handleInputChange}
                disabled={disabled}
            />

            {errorPositionBottom &&
                <InputError id={errorId} message={errorMessage} />
            }
        </div>
    );
});
