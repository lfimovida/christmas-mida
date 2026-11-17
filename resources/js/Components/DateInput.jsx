import { forwardRef, useId, useEffect, useRef } from "react";
import InputError from "./InputError";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { cn } from "@/lib/utils";
import { fieldClass } from "@/lib/fieldStyles";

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

    // Set max date attribute if provided (for birth dates)
    const maxDateValue = maxDate || (title?.toLowerCase().includes('nascimento') ? new Date().toISOString().split('T')[0] : null);

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                htmlFor={fieldId}
                errorId={errorId}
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
                id={fieldId}
                aria-invalid={errorMessage ? true : props["aria-invalid"]}
                aria-describedby={errorMessage ? errorId : props["aria-describedby"]}
                type="date"
                max={maxDateValue || props.max}
                className={cn(fieldClass({ size: "md", invalid: !!errorMessage }), "mt-1", className)}
                ref={input}
                placeholder={errorMessage || props.placeholder}
                disabled={disabled}

            />
            {errorPositionBottom && <InputError id={errorId} message={errorMessage} />}
        </div>
    );
});
