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
        children,
        noUppercase = false,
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
        // Create synthetic event with name and value to match standard input behavior
        if (onChange) {
            const syntheticEvent = {
                target: {
                    name: props.name || '',
                    value: e.target.value
                }
            };
            onChange(syntheticEvent);
        }
    };

    // Check if options are objects with id/name structure
    const isObjectOptions = options.length > 0 && typeof options[0] === 'object' && 'id' in options[0];
    const hasChildren = children !== undefined && children !== null;

    return (
        <div className={`flex flex-col ${disabled ? 'opacity-60' : ''}`}>
            <TitleWithErrorInput title={title} optional={optional} errorMessage={errorMessage} noUppercase={noUppercase} />

            <select
                {...props}
                ref={input}
                value={value || ""}
                onChange={handleChange}
                disabled={disabled}
                className={`${errorMessage ? 'border border-red-500 focus:border-red-500' : 'border-none focus:border-none'} focus:ring-0 rounded-3xl h-full block w-full bg-primary-light text-black ${disabled ? 'cursor-not-allowed' : ''} ${className}`}
            >
                {/* If children are provided, render them directly */}
                {hasChildren ? (
                    children
                ) : (
                    <>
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
                    </>
                )}
            </select>
        </div>
    );
});




