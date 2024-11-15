import { forwardRef, useEffect, useRef } from "react";

export default forwardRef(function DateInput(
    {
        className = "",
        isFocused = false,
        errorMessage = null,
        withBorder = false,
        title = null,
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();
    const placeholderProps = "mt-1 block w-full bg-lf-light-gray text-black " + (errorMessage && "placeholder-red-500");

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
        <input
            {...props}
            type="date"
            className={
                (withBorder ? 'border' : 'border-none') + " focus:ring-0 rounded-3xl h-full " + placeholderProps + " " + className
            }
            ref={input}
            placeholder={errorMessage || props.placeholder}
        />
        </div>
    );
});
