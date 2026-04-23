import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";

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

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, []);

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                titleColor={titleColor}
                disabled={disabled}
            />

            <textarea
                {...props}
                type={type}
                className={
                    "focus:ring-0 rounded-3xl min-h-[6rem] mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : className.includes('border')
                            ? "focus:ring-0 "
                            : "border-none focus:border-none focus:ring-0 ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ") +
                    " " +
                    className
                }
                ref={input}
                disabled={disabled}
            />
        </div>
    );
});
