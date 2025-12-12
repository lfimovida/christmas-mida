import { forwardRef, useEffect, useRef } from "react";
import InputError from "./InputError";
import TitleWithErrorInput from "./TitleWithErrorInput";

export default forwardRef(function SelectInput(
    {
        title = null,
        options = [],
        value = "",
        onChange,
        errorMessage = null,
        optional = false,
        disabled = false,
        placeholder = "Selecione...",
        className = "",
        isFocused = false,
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();

    useEffect(() => {
        if (isFocused) {
            input.current?.focus();
        }
    }, [isFocused]);

    const handleChange = (e) => {
        if (disabled) return;
        onChange(e.target.value);
    };

    // Check if options are objects with id/name structure
    const isObjectOptions = options.length > 0 && typeof options[0] === 'object' && 'id' in options[0];

    return (
        <div className={`flex flex-col ${disabled ? 'opacity-60' : ''}`}>
            <TitleWithErrorInput title={title} optional={optional} errorMessage={errorMessage} />
            
            <select
                {...props}
                ref={input}
                value={value || ""}
                onChange={handleChange}
                disabled={disabled}
                className={`border-none focus:ring-0 rounded-3xl h-full mt-1 block w-full bg-primary-light text-black ${className}`}
            >
                {optional && <option value="">{placeholder}</option>}
                {isObjectOptions
                    ? options.map((option, i) => (
                        <option key={i} value={option.id}>
                            {option.name}
                        </option>
                    ))
                    : options.map((option, i) => (
                        <option key={i} value={option}>
                            {option}
                        </option>
                    ))
                }
            </select>
        </div>
    );
});




