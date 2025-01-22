import CheckBox from "../Checkbox";

export default function OptionsReadOnly ({ title, options, value }) {
    return (
        <div>
            <h2 className="uppercase text-sm font-semibold mb-2">{title}</h2>
            <div className="space-y-2">
                {options.map((item) => (
                    <CheckBox
                        key={item}
                        label={item}
                        checked={value === item}
                        className="uppercase"
                    />
                ))}
            </div>
        </div>
    );
};
