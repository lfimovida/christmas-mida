import { forwardRef, useId, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";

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
                className={
                    className +
                    " rounded-3xl h-full w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-2 focus:ring-red-300 "
                        : className.includes('border')
                            ? "focus:ring-2 focus:ring-accent "
                            : "border border-transparent focus:border-primary focus:ring-2 focus:ring-accent ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ")
                }
                ref={input}
            />
        </div>
    );
});
