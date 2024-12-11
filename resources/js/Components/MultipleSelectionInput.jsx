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
}) {
    const [selectedOptions, setSelectedOptions] = useState([]);

    useEffect(() => {
        if (eloquent) {
            // Filter mandatory options
            const mandatoryOptions = options
                .filter((item) => item.mandatory)
                .map((item) => `${item.id}`);

            // Append mandatory options to selected_coverages
            setSelectedOptions(mandatoryOptions);
            // Append mandatory options
            if (mandatoryOptions.length !== 0) {
                setSelectedOptions(mandatoryOptions);
                onChange(mandatoryOptions);
            }
        }
    }, []);

    const handleOptionsChange = (e, mandatory) => {
        const { checked, value } = e.target;

        if (mandatory) return;

        console.log(value);

        let previousOptions = [...selectedOptions];
        let updatedOptions = null;
        if (checked) {
            updatedOptions = [...previousOptions, value];
        } else {
            const newCoverages = previousOptions.filter(function (item) {
                console.log(item);
                return item !== value;
            });
            updatedOptions = newCoverages;
        }

        console.log(updatedOptions);
        setSelectedOptions(updatedOptions);
        onChange(updatedOptions);
    };

    const isOptionChecked = (coverage) => {
        return selectedOptions.includes(coverage);
    };

    return (
        <div className="flex flex-col">
            <div className="inline-flex">
                <span className="text-lf-blue uppercase font-bold">
                    {title}
                </span>
                {!optional && (
                    <span className="text-lf-orange uppercase font-bold">
                        *
                    </span>
                )}
            </div>

            {errorMessage && (
                <InputError className="mt-1" message={errorMessage} />
            )}

            {eloquent && (
                <div className="mt-2">
                    {options.map((item, i) => (
                        <div key={i}>
                            <CheckboxInput
                                checked={isOptionChecked(`${item.id}`)}
                                value={item.id}
                                onChange={(e) =>
                                    handleOptionsChange(e, item.mandatory)
                                }
                                name={item.name}
                            />
                        </div>
                    ))}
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
