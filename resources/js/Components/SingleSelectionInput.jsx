import { useState, useEffect } from "react";
import CheckboxInput from "./CheckboxInput";
import InputError from "./InputError";

export default function SingleSelectionInput({
    options,
    errorMessage,
    onChange,
    title,
    value,
    optional = false,
    eloquent = false,
}) {
    const [selectedOption, setSelectedOption] = useState("");

    const handleOptionChange = (e) => {
        const newData = e.target.value != selectedOption ? e.target.value : "";
        setSelectedOption(newData);
        onChange(newData);
    };

    useEffect(() => {

        if (value != null || value !== "") {
            setSelectedOption(value);
            onChange(value);
        } else {
            // Reset state when the component mounts
            setSelectedOption("");
            onChange("");
        }


        return () => {
            // Reset or cleanup logic when the component unmounts
            setSelectedOption("");
            onChange("");
        };
    }, []); // Only runs on mount and unmount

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
                                checked={selectedOption == item.id}
                                value={item.id}
                                onChange={handleOptionChange}
                                name={item.display_name ?? item.name}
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
                                checked={selectedOption == item}
                                value={item}
                                onChange={handleOptionChange}
                                name={item}
                            />
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
