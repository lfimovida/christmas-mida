import { useState, useEffect } from "react";
import CheckboxInput from "../CheckboxInput";

export default function CoveragesSelector({ coverages, onChange }) {
    const [selectedOptions, setSelectedOptions] = useState([]);

    useEffect(() => {
        // Filter mandatory options
        const mandatoryCoverages = coverages
            .filter((item) => item.mandatory)
            .map((item) => `${item.name}`);

        // Append mandatory options to selected_coverages
        setSelectedOptions(mandatoryCoverages);
        // Append mandatory options
        if (mandatoryCoverages.length !== 0) {
            setSelectedOptions(mandatoryCoverages);
            onChange(mandatoryCoverages);
        }
    }, []);

    const handleOptionsChange = (e, mandatory) => {
        const { checked, value } = e.target;

        if (mandatory) return;

        let previousOptions = [...selectedOptions];
        let updatedOptions = null;
        if (checked) {
            updatedOptions = [...previousOptions, value];
        } else {
            const newCoverages = previousOptions.filter(function (item) {
                return item !== value;
            });
            updatedOptions = newCoverages;
        }

        setSelectedOptions(updatedOptions);
        onChange(updatedOptions);
    };

    const isOptionChecked = (coverage) => {
        return selectedOptions.includes(coverage);
    };

    return (
        <>
            {coverages.map((item, i) => (
                <div
                    key={i}
                    className="w-full mt-2 pb-2 uppercase text-primary flex justify-between "
                >
                    <CheckboxInput
                        key={i}
                        checked={isOptionChecked(item.name)}
                        className="bg-neutral-50 p-3"
                        value={item.name}
                        onChange={(e) => handleOptionsChange(e, item.mandatory)}
                        name={item.name}
                        disabled={item.mandatory}
                        labelTextColor="text-primary"
                    ></CheckboxInput>
                </div>
            ))}
        </>
    );
}
