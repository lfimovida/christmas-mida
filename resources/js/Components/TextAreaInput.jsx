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
        titleColor = "text-lf-blue",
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
            />

            <textarea
                {...props}
                type={type}
                className={
                    "focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-lf-light-gray text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : "border-none focus:border-none focus:ring-0 ") +
                    " " +
                    className
                }
                ref={input}
            />
        </div>
    );
});
