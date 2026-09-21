import { forwardRef, useEffect, useRef } from "react";
import InputError from "./InputError";
import TitleWithErrorInput from "./TitleWithErrorInput";

export default forwardRef(function DateInput(
    {
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        titleColor = "text-primary",
        optional = false,
        disabled = null,
        maxDate = null, // Add maxDate prop for birth dates
        noUppercase = false,
        // LF-100259 — como no NumberInput: a mensagem sai DEBAIXO do campo em
        // vez de por cima do título (útil nos campos sem título).
        errorPositionBottom = false,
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

    // Set max date attribute if provided (for birth dates)
    const maxDateValue = maxDate || (title?.toLowerCase().includes('nascimento') ? new Date().toISOString().split('T')[0] : null);

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                titleColor={titleColor}
                disabled={disabled}
                noUppercase={noUppercase}
                hideError={errorPositionBottom}
            />
            <input
                {...props}
                type="date"
                max={maxDateValue || props.max}
                className={
                    "focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                        : "border-none focus:border-none focus:ring-0 ") +
                    " " +
                    className + (disabled ? ' text-opacity-50 cursor-not-allowed' : '')
                }
                ref={input}
                placeholder={errorMessage || props.placeholder}
                disabled={disabled}

            />
            {errorPositionBottom && <InputError message={errorMessage} />}
        </div>
    );
});
