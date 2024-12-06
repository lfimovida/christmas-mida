import { forwardRef, useEffect, useRef } from "react";

export default forwardRef(function DateInput(
    {
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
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
            {title && (
                <div className="inline-flex">
                    <span className="text-lf-blue uppercase font-bold">
                        {title}
                    </span>
                    <span className="text-lf-orange uppercase font-bold">
                        *
                    </span>
                </div>
            )}

            {errorMessage && (
                <span className="text-red-500 text-xs mb-2">
                    {errorMessage}
                </span>
            )}
            <input
                {...props}
                type="date"
                className={
                    " focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-lf-light-gray text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                        : "border-none focus:border-none focus:ring-0 ") +
                    " " +
                    className
                }
                ref={input}
                placeholder={errorMessage || props.placeholder}
            />
        </div>
    );
});
