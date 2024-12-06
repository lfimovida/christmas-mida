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

    const handleInputChange = (e) => {
        const newValue = e.target.value;
        // Allow only digits and a single "+" at the beginning, and ensure a maximum of 9 digits
        if (
            /^(\+)?\d*$/.test(newValue) &&
            newValue.replace(/\D/g, "").length <= 9
        ) {
            props.onChange && props.onChange(e);
        }
    };

    return (
        <div className="flex flex-col">
         <TitleWithErrorInput title={title} errorMessage={errorMessage} optional={optional}/>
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
        </div>
    );
});
