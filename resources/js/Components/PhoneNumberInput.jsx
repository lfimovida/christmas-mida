import { forwardRef, useEffect, useRef } from "react";

export default forwardRef(function PhoneNumberInput(
    {
        type = "text", // Keep as "text" to control allowed characters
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
    const placeholderProps =
        "mt-1 block w-full bg-lf-light-gray text-black " +
        (errorMessage && "placeholder-red-500");

    useEffect(() => {
        if (isFocused) {
            input.current.focus();
        }
    }, [isFocused]);

    const handleInputChange = (e) => {
        const newValue = e.target.value;
        // Allow only digits and a single "+" at the beginning
        if (/^(\+)?\d*$/.test(newValue)) {
            props.onChange && props.onChange(e);
        }
    };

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
                type={type}
                className={
                    (withBorder ? "border " : "border-none ") +
                    "focus:ring-0 rounded-3xl h-full " +
                    placeholderProps +
                    " " +
                    className
                }
                ref={input}
                placeholder={errorMessage || props.placeholder}
                onChange={handleInputChange}
            />
        </div>
    );
});
