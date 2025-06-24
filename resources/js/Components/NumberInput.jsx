import { forwardRef, useEffect, useRef } from "react";
import InputError from "./InputError";
import TitleWithErrorInput from "./TitleWithErrorInput";

export default forwardRef(function NumberInput(
    {
        type = "text", // Keep as "text" to control allowed characters
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        titleColor = "text-lf-blue",
        optional = false,
        errorPositionBottom = false,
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

    const handleInputChange = (e) => {
        const newValue = e.target.value;
        // Allow only digits
        if (/^\d*$/.test(newValue)) {
            props.onChange && props.onChange(e);
        }
    };

    return (
        <div className="flex flex-col">
            <TitleWithErrorInput
                title={title}
                errorMessage={errorMessage}
                optional={optional}
                titleColor={titleColor}
                hideError={errorPositionBottom}
            />
            <input
                {...props}
                type={type}
                className={
                    "focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-lf-light-gray text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 " // Keep red border on focus
                        : "border-none focus:border-none focus:ring-0 ") +
                    " " +
                    className
                }
                ref={input}
                onChange={handleInputChange}
            />

            {errorPositionBottom &&
                <InputError message={errorMessage} />
            }
        </div>
    );
});
