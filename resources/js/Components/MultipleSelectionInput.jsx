import CheckboxInput from "./CheckboxInput";
import { useState, useEffect } from "react";
import InputError from "./InputError";

export default function MultipleSelectionInput({
    options,
    errorMessage,
    onChange,
    title,
    optional = false,
    eloquent = false,
    initialValue = [],
    value, // Add value prop for controlled component
}) {
    // Use value prop if provided, otherwise use initialValue
    const effectiveValue = value !== undefined ? value : initialValue;
    const [selectedOptions, setSelectedOptions] = useState(effectiveValue);

    // Helper function to determine if an option is mandatory based on name pattern
    const isOptionMandatory = (item) => {
        if (!eloquent || !item) return false;
        // Check name pattern first (frontend logic takes precedence)
        if (item.name && item.name.includes('Seguro Base')) {
            return true;
        }
        // Fallback to database mandatory field if name pattern doesn't match
        return item.mandatory === true;
    };

    useEffect(() => {
        // Get mandatory options if eloquent is true
        // Use name-based logic: only "Seguro Base" should be mandatory
        const mandatoryOptions = eloquent
            ? options
                  .filter((item) => isOptionMandatory(item))
                  .map((item) => `${item.id}`)
            : [];

        // Get all valid option IDs for validation
        const validOptionIds = eloquent
            ? options.map((item) => `${item.id}`)
            : [];

        // Update when value prop changes
        if (value !== undefined) {
            if (value && value.length > 0) {
                const stringValues = value.map(v => String(v));
                // Filter out invalid option IDs (defensive check)
                const validValues = stringValues.filter(v => validOptionIds.includes(v));
                
                // If eloquent, ensure mandatory options are always included
                if (eloquent && mandatoryOptions.length > 0) {
                    // Start with mandatory options, then add valid user selections
                    const mergedOptions = [...new Set([...mandatoryOptions, ...validValues])];
                    setSelectedOptions(mergedOptions);
                    // Only call onChange if the merged options are different from the provided value
                    if (JSON.stringify(mergedOptions.sort()) !== JSON.stringify(stringValues.sort())) {
                        if (onChange) {
                            onChange(mergedOptions);
                        }
                    }
                } else {
                    setSelectedOptions(validValues.length > 0 ? validValues : stringValues);
                }
            } else {
                // Empty value - if eloquent, set to mandatory options only
                if (eloquent && mandatoryOptions.length > 0) {
                    setSelectedOptions(mandatoryOptions);
                    if (onChange) {
                        onChange(mandatoryOptions);
                    }
                } else {
                    setSelectedOptions([]);
                }
            }
        } else if (initialValue && initialValue.length > 0) {
            // Convert to strings if needed for consistency
            const stringValues = initialValue.map(v => String(v));
            // Filter out invalid option IDs (defensive check)
            const validValues = stringValues.filter(v => validOptionIds.includes(v));
            
            // If eloquent, ensure mandatory options are always included
            if (eloquent && mandatoryOptions.length > 0) {
                // Start with mandatory options, then add valid user selections
                const mergedOptions = [...new Set([...mandatoryOptions, ...validValues])];
                setSelectedOptions(mergedOptions);
                if (onChange) {
                    onChange(mergedOptions);
                }
            } else {
                setSelectedOptions(validValues.length > 0 ? validValues : stringValues);
                if (onChange) {
                    onChange(validValues.length > 0 ? validValues : stringValues);
                }
            }
        } else if (eloquent && mandatoryOptions.length > 0) {
            // No value provided, but eloquent is true - set mandatory options
            setSelectedOptions(mandatoryOptions);
            if (onChange) {
                onChange(mandatoryOptions);
            }
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [value, initialValue, eloquent, options]);

    const handleOptionsChange = (e, mandatory, itemId) => {
        const { checked, value } = e.target;

        if (mandatory) return;

        // Get mandatory options to ensure they're always included
        // Use name-based logic: only "Seguro Base" should be mandatory
        const mandatoryOptions = eloquent
            ? options
                  .filter((item) => isOptionMandatory(item))
                  .map((item) => `${item.id}`)
            : [];

        let previousOptions = [...selectedOptions];
        let updatedOptions = null;
        if (checked) {
            updatedOptions = [...new Set([...previousOptions, value])];
        } else {
            const newCoverages = previousOptions.filter(function (item) {
                return item !== value;
            });
            updatedOptions = newCoverages;
        }

        // Ensure mandatory options are always included
        if (eloquent && mandatoryOptions.length > 0) {
            updatedOptions = [...new Set([...mandatoryOptions, ...updatedOptions])];
        }

        setSelectedOptions(updatedOptions);
        onChange(updatedOptions);
    };

    const isOptionChecked = (coverage) => {
        // If eloquent mode, check if this coverage is mandatory
        if (eloquent) {
            const coverageItem = options.find(item => `${item.id}` === coverage);
            if (coverageItem && isOptionMandatory(coverageItem)) {
                return true; // Mandatory options are always checked
            }
        }
        return selectedOptions.includes(coverage);
    };

    return (
        <div className="flex flex-col">
            <div className="inline-flex">
                <span className="text-primary uppercase font-bold">
                    {title}
                </span>
                {!optional && (
                    <span className="text-accent uppercase font-bold">
                        *
                    </span>
                )}
            </div>

            {errorMessage && (
                <InputError className="mt-1" message={errorMessage} />
            )}

            {eloquent && (
                <div className="mt-2">
                    {options.map((item, i) => {
                        const isMandatory = isOptionMandatory(item);
                        return (
                            <div key={i}>
                                <CheckboxInput
                                    checked={isOptionChecked(`${item.id}`)}
                                    value={item.id}
                                    disabled={isMandatory}
                                    onChange={(e) =>
                                        handleOptionsChange(e, isMandatory, item.id)
                                    }
                                    name={item.name}
                                    className={
                                        isMandatory ? "opacity-70 cursor-not-allowed" : ""
                                    }
                                    labelTextColor={
                                        isMandatory ? "text-gray-500" : "text-black"
                                    }
                                />
                            </div>
                        );
                    })}
                </div>
            )}

            {!eloquent && (
                <div className="mt-2">
                    {options.map((item, i) => (
                        <div key={i}>
                            <CheckboxInput
                                checked={isOptionChecked(item)}
                                value={item}
                                onChange={(e) => handleOptionsChange(e, false)}
                                name={item}
                            />
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
