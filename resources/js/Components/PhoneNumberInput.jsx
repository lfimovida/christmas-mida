import { forwardRef, useEffect, useRef } from "react";
import TitleWithErrorInput from "./TitleWithErrorInput";
import { cn } from "@/lib/utils";
import { fieldClass } from "@/lib/fieldStyles";

export default forwardRef(function PhoneNumberInput(
    {
        type = "text", // Keep as "text" to control allowed characters
        className = "",
        isFocused = false,
        errorMessage = null,
        title = null,
        optional = false,
        disabled = false,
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
        // Allow only digits and a single "+" at the beginning
        if (/^(\+)?\d*$/.test(newValue)) {
            props.onChange && props.onChange(e);
        }
    };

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
                disabled={disabled}
                className={cn(fieldClass({ size: "md", invalid: !!errorMessage }), "mt-1", className)}
                ref={input}
                onChange={handleInputChange}
            />
        </div>
    );
});
