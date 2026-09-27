import { forwardRef, useId, useRef } from "react";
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
        hint = null,
        placeholder = "",
        ...props
    },
    ref
) {
    const input = ref ? ref : useRef();

    // LF-1136 — o input precisa de um id para o título ser um <label> a
    // sério e para a legenda («hint») ficar ligada por aria-describedby; sem
    // isso um leitor de ecrã lê o campo sem nome e nunca chega à legenda.
    const autoId = useId();
    const inputId = props.id || `nif-${autoId}`;
    const hintId = hint ? `${inputId}-hint` : undefined;
    const errorId = errorMessage ? `${inputId}-error` : undefined;
    const describedBy = [props["aria-describedby"], hintId, errorId].filter(Boolean).join(" ") || undefined;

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
        // Just notify the parent — it is responsible for clearing the value
        // alongside the flag in a single update so neither side wins a race.
        // (Inertia's setData(key, value) snapshots prev state per call, so two
        // back-to-back calls clobber each other.)
        onForeignChange?.(e.target.checked);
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
                htmlFor={inputId}
                errorId={`${inputId}-error`}
            />
            <input
                {...props}
                id={inputId}
                aria-describedby={describedBy}
                aria-invalid={errorMessage ? true : undefined}
                type="text"
                inputMode={isForeign ? "text" : "numeric"}
                className={
                    "rounded-3xl min-h-[3rem] h-12 mt-1 block w-full bg-primary-light text-black " +
                    (errorMessage
                        ? "border border-red-500 focus:border-red-500 focus:ring-2 focus:ring-red-300 "
                        : "border border-transparent focus:border-primary focus:ring-2 focus:ring-accent ") +
                    (disabled ? " opacity-50 cursor-not-allowed " : " ") +
                    " " +
                    className
                }
                ref={input}
                onChange={handleInputChange}
                disabled={disabled}
                maxLength={isForeign ? 20 : 9}
                placeholder={isForeign ? "Ex: AB123456789" : placeholder}
            />

            {hint && (
                <p id={hintId} className="mt-1 text-xs text-primary">{hint}</p>
            )}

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
                <InputError id={`${inputId}-error`} message={errorMessage} />
            }
        </div>
    );
});
