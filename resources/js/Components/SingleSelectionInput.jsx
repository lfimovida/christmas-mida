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
