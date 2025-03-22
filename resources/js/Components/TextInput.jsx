import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";

export default forwardRef(function TextInput(
    {
        type = "text",
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        titleColor = "text-lf-blue",
        optional = false,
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
                />
            )}

            <input
                {...props}
                type={type}
                className={
                    className +
                    " rounded-3xl h-full mt-1 w-full bg-lf-light-gray text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                        : "border-none focus:border-none focus:ring-0 ")
                }
                ref={input}
            />
        </div>
    );
});
