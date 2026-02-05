import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";

export default forwardRef(function MonetaryInput(
    {
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        optional = false,
        disabled = null,
        value = "",
        onChange,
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
                disabled={disabled}
            />

            <input
                {...props}
                type="number"
                step="0.01"
                min="0"
                ref={input}
                className={
                    "focus:ring-0 rounded-3xl min-h-[3rem] h-12 mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : "border-none focus:border-none focus:ring-0 ") +
                    (disabled ? " opacity-50 " : " ") +
                    " " +
                    className
                }
                value={value}
                onChange={onChange}
                disabled={disabled}
            />
        </div>
    );
});
