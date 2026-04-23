import { useState, useEffect } from "react";
import CheckboxInput from "./CheckboxInput";
import InputError from "./InputError";
import { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider } from "./ui/tooltip";
import { FaInfoCircle } from "react-icons/fa";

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
                <span className={`text-primary uppercase font-bold ${disabled ? 'text-gray-500' : ''}`}>
                    {title}
                </span>
                {!optional && (
                    <span className="text-accent uppercase font-bold">
                        *
                    </span>
                )}
                {tooltipContent && (
                    <TooltipProvider>
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <button
                                    type="button"
                                    className="text-primary hover:text-primary-dark transition-colors"
                                    onClick={(e) => e.preventDefault()}
                                >
                                    <FaInfoCircle size={14} />
                                </button>
                            </TooltipTrigger>
                            <TooltipContent className="max-w-md">
                                {tooltipContent}
                            </TooltipContent>
                        </Tooltip>
                    </TooltipProvider>
                )}
            </div>
            {errorMessage && (
                <InputError className="mt-1" message={errorMessage} />
            )}

            {eloquent && (
                <div className={`mt-2 ${disabled ? 'pointer-events-none' : ''}`}>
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
                <div className={`mt-2 ${disabled ? 'pointer-events-none' : ''}`}>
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
