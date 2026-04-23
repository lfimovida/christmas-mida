import { forwardRef, useRef } from "react";
import InputError from "./InputError";
import TitleWithErrorInput from "./TitleWithErrorInput";
import CheckboxInput from "./CheckboxInput";

export default forwardRef(function NifInput(
    {
        className = "",
        errorMessage = null,
        title = null,
        titleColor = "text-primary",
        optional = false,
        errorPositionBottom = false,
        disabled = false,
        isForeign = false,
        onForeignChange = null,
        noUppercase = false,
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();

    const handleInputChange = (e) => {
        let newValue = e.target.value;

        if (isForeign) {
            // Foreign NIF: alphanumeric only, convert to uppercase
            newValue = newValue.toUpperCase().replace(/[^A-Z0-9]/g, '');
            if (newValue.length > 20) {
                newValue = newValue.slice(0, 20);
            }
        } else {
            // Portuguese NIF: digits only
            newValue = newValue.replace(/[^\d]/g, '');
            if (newValue.length > 9) {
                newValue = newValue.slice(0, 9);
            }
        }

        e.target.value = newValue;
        props.onChange && props.onChange(e);
    };

    const handleForeignToggle = (e) => {
        if (onForeignChange) {
            onForeignChange(e.target.checked);
            // Clear the value when toggling modes
            if (props.onChange) {
                // Create a proper synthetic event with all expected properties
                const syntheticEvent = {
                    target: {
                        name: props.name,
                        value: '',
                        type: 'text',
                    },
                    currentTarget: {
                        name: props.name,
                        value: '',
                        type: 'text',
                    },
                    type: 'change',
                    preventDefault: () => {},
                    stopPropagation: () => {},
                    persist: () => {},
                    nativeEvent: e.nativeEvent,
                };
                props.onChange(syntheticEvent);
            }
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
                disabled={disabled}
                noUppercase={noUppercase}
            />
            <input
                {...props}
                type="text"
                className={
                    "focus:ring-0 rounded-3xl min-h-[3rem] h-12 mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-0 "
                        : "border-none focus:border-none focus:ring-0 ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ") +
                    " " +
                    className
                }
                ref={input}
                onChange={handleInputChange}
                disabled={disabled}
                maxLength={isForeign ? 20 : 9}
                placeholder={isForeign ? "Ex: AB123456789" : ""}
            />

            {onForeignChange && (
                <div className="mt-2">
                    <CheckboxInput
                        name="isForeignNIF"
                        labelName="NIF Estrangeiro"
                        checked={isForeign}
                        onChange={handleForeignToggle}
                        disabled={disabled}
                    />
                </div>
            )}

            {errorPositionBottom &&
                <InputError message={errorMessage} />
            }
        </div>
    );
});
