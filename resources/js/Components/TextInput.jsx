import { forwardRef, useEffect, useRef } from "react";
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

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    return (
        <div className="flex flex-col w-full">
            {title && (
                <TitleWithErrorInput
                    title={title}
                    errorMessage={errorMessage}
                    optional={optional}
                    titleColor={titleColor}
                    noUppercase={noUppercase}
                />
            )}

            <input
                {...props}
                type={type}
                disabled={disabled}
                className={
                    className +
                    " rounded-3xl h-full w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : className.includes('border')
                            ? "focus:ring-0 "
                            : "border-none focus:border-none focus:ring-0 ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ")
                }
                ref={input}
            />
        </div>
    );
});
