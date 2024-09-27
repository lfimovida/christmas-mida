import { forwardRef, useEffect, useRef } from "react";
import InputError from "@/Components/InputError";

export default forwardRef(function TextInput(
    {
        type = "text",
        className = "",
        isFocused = false,
        errorMessage = null,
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
        <>
            <InputError className="mb-1" message={errorMessage} />
            <input
                {...props}
                type={type}
                className={
                    "border-none focus:ring-0 rounded-3xl shadow-sm" + className
                }
                ref={input}
            />
        </>
    );
});
