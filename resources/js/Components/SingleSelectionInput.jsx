import { useState, useEffect } from "react";
import CheckboxInput from "./CheckboxInput";
import InputError from "./InputError";
import InfoTip from "@/Components/InfoTip";

export default function SingleSelectionInput({
    options,
    errorMessage,
    onChange,
    title,
    value,
    optional = false,
    eloquent = false,
    disabled = false,
    tooltipContent = null,
    listClassName = "",
    // LF-100389 (UX U19): "radio" draws the one-of-many choice as a radio
    // group (fieldset + legend, arrow keys between options). Same values, same
    // onChange; the default keeps the checkbox look everywhere else.
    variant = "checkbox",
}) {
    const [selectedOption, setSelectedOption] = useState("");

    const handleOptionChange = (e) => {
        if (disabled) {
            return;
        }
        const newData = e.target.value != selectedOption ? e.target.value : "";
        setSelectedOption(newData);
        onChange(newData);
    };

    useEffect(() => {
        if (value != null && value !== "") {
            setSelectedOption(value);
        } else {
            setSelectedOption("");
        }
    }, [value]);

    if (variant === "radio" && eloquent) {
        const groupName = `single-selection-${String(title ?? "").toLowerCase().replace(/[^a-z0-9]+/g, "-")}`;
        return (
            <fieldset className={`flex flex-col ${disabled ? 'opacity-60' : ''}`} disabled={disabled} aria-invalid={errorMessage ? true : undefined}>
                <legend className={`inline-flex items-center gap-2 text-primary uppercase font-bold ${disabled ? 'text-neutral-600' : ''}`}>
                    {title}
                    {!optional && <span className="text-accent-ink uppercase font-bold" aria-hidden="true">*</span>}
                </legend>
                {errorMessage && <InputError className="mt-1" message={errorMessage} />}
                <div className={`mt-2 ${listClassName}`}>
                    {options.map((item) => (
                        <label key={item.id} className="flex min-h-11 items-center gap-2">
                            <input
                                type="radio"
                                name={groupName}
                                value={item.id}
                                checked={selectedOption == item.id}
                                onChange={(e) => { if (!disabled) { setSelectedOption(e.target.value); onChange(e.target.value); } }}
                                disabled={disabled || !!item.disabled}
                                className="h-5 w-5 border-neutral-300 text-primary focus:ring-primary disabled:cursor-not-allowed"
                            />
                            <span className={`text-black ${disabled || item.disabled ? 'opacity-50' : 'cursor-pointer select-none'}`}>{item.display_name ?? item.name}</span>
                        </label>
                    ))}
                </div>
            </fieldset>
        );
    }

    return (
        <div className={`flex flex-col ${disabled ? 'opacity-60' : ''}`}>
            <div className="inline-flex items-center gap-2">
                <span className={`text-primary uppercase font-bold ${disabled ? 'text-neutral-600' : ''}`}>
                    {title}
                </span>
                {!optional && (
                    <span className="text-accent-ink uppercase font-bold">
                        *
                    </span>
                )}
                {tooltipContent && (
                    <InfoTip
                        size={14}
                        className="text-primary hover:text-primary-dark transition-colors"
                        contentClassName="max-w-md text-sm"
                    >
                        {tooltipContent}
                    </InfoTip>
                )}
            </div>
            {errorMessage && (
                <InputError className="mt-1" message={errorMessage} />
            )}

            {eloquent && (
                <div className={`mt-2 ${listClassName} ${disabled ? 'pointer-events-none' : ''}`}>
                    {options.map((item, i) => (
                        <div key={i}>
                            <CheckboxInput
                                checked={selectedOption == item.id}
                                value={item.id}
                                onChange={handleOptionChange}
                                name={item.display_name ?? item.name}
                                disabled={disabled || !!item.disabled}
                            />
                        </div>
                    ))}
                </div>
            )}

            {!eloquent && (
                <div className={`mt-2 ${listClassName} ${disabled ? 'pointer-events-none' : ''}`}>
                    {options.map((item, i) => (
                        <div key={i}>
                            <CheckboxInput
                                checked={selectedOption == item}
                                value={item}
                                onChange={handleOptionChange}
                                name={item}
                                disabled={disabled}
                            />
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
