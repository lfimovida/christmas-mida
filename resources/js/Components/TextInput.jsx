import { forwardRef, useId, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { cn } from "@/lib/utils";
import { fieldClass } from "@/lib/fieldStyles";

export default forwardRef(function TextInput(
    {
        type = "text",
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        titleColor = "text-primary",
        optional = false,
        noUppercase = false,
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
            input.current?.focus?.();
        }
    }, [isFocused]);

    return (
        <div className="flex flex-col w-full">
            {title && (
                <TitleWithErrorInput
                htmlFor={fieldId}
                errorId={errorId}
                    title={title}
                    errorMessage={errorMessage}
                    optional={optional}
                    titleColor={titleColor}
                    noUppercase={noUppercase}
                />
            )}

            <input
                {...props}
                id={fieldId}
                aria-invalid={errorMessage ? true : props["aria-invalid"]}
                aria-describedby={errorMessage ? errorId : props["aria-describedby"]}
                type={type}
                disabled={disabled}
                className={cn(fieldClass({ size: "md", invalid: !!errorMessage }), className)}
                ref={input}
            />
        </div>
    );
});
