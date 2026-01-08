import CheckBox from "../Checkbox";

export default function OptionsReadOnly ({ title, options, value }) {
    return (
        <div>
            <h2 className="uppercase text-sm font-semibold mb-2">{title}</h2>
            <div className="space-y-2 opacity-60">
                {options.map((item) => (
                    <CheckBox
                        key={item}
                        label={item}
                        checked={Array.isArray(value) ? value.includes(item) : value === item}
                        className="uppercase"
                        disabled
                    />
                ))}
            </div>
        </div>
    );
};
