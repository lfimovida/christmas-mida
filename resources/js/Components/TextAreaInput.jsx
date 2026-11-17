import { forwardRef, useId, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { cn } from "@/lib/utils";
import { fieldClass } from "@/lib/fieldStyles";

export default forwardRef(function TextAreaInput(
    {
        type = "text",
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        optional = false,
        titleColor = "text-primary",
        disabled = false,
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
    }, []);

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
            />

            <textarea
                {...props}
                id={fieldId}
                aria-invalid={errorMessage ? true : props["aria-invalid"]}
                aria-describedby={errorMessage ? errorId : props["aria-describedby"]}
                type={type}
                className={cn(fieldClass({ multiline: true, invalid: !!errorMessage }), "mt-1", className)}
                ref={input}
                disabled={disabled}
            />
        </div>
    );
});
