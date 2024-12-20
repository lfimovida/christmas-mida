import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "@/Components/TitleWithErrorInput";

export default forwardRef(function TextInput2(
    {
        type = "text",
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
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
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
            />

            <input
                {...props}
                type={type}
                className={
                    "border-0 bg-white text-lf-blue p-4 uppercase rounded-full font-semibold placeholder:font-ligth " +
                    className +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                        : "border-none focus:border-none focus:ring-0 ")

                }
                ref={input}
            />
        </div>
    );
});
