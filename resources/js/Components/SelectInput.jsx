import { forwardRef, useId, useEffect, useRef } from "react";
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
    // LF-100369 C1 — o título sai como <label htmlFor> e o erro fica ligado ao
    // campo (aria-describedby): sem isto o input não tinha nome acessível.
    const autoId = useId();
    const fieldId = props.id ?? autoId;
    const errorId = `${fieldId}-error`;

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
        <div className={`flex flex-col ${disabled ? 'opacity-50' : ''}`}>
            <TitleWithErrorInput
                htmlFor={fieldId}
                errorId={errorId} title={title} optional={optional} errorMessage={errorMessage} noUppercase={noUppercase} />

            <select
                {...props}
                id={fieldId}
                aria-invalid={errorMessage ? true : props["aria-invalid"]}
                aria-describedby={errorMessage ? errorId : props["aria-describedby"]}
                ref={input}
                value={value || ""}
                onChange={handleChange}
                disabled={disabled}
                className={`${errorMessage ? 'border border-red-500 focus:border-red-500 focus:ring-red-300' : 'border border-transparent focus:border-primary focus:ring-accent'} focus:ring-2 rounded-3xl h-full block w-full bg-primary-light text-black ${disabled ? 'cursor-not-allowed' : ''} ${className}`}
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




