export default function CheckBox({
    label,
    checked = false,
    styled = "default",
}) {
    const style = {
        default: {
            color: "text-white",
            bgColor: "bg-primary-light",
            bgChecked: "checked:bg-accent hover:bg-accent text-accent-ink",
        },
        gray: {
            color: "text-black",
            bgColor: "bg-neutral-200",
            bgChecked: "bg-neutral-500",
        },
    };

    // Selecionar estilo com fallback
    const styleSelected = style[styled] || style.default;

    return (
        <div className="flex items-center space-x-2">
            <input
                type="checkbox"
                className={`border-none rounded-none w-6 h-6 ${
                    checked ? styleSelected.bgChecked : styleSelected.bgColor
                }`}
                checked={checked}
                disabled
            />

            {/* Texto */}
            <span className={styleSelected.color}>{label}</span>
        </div>
    );
}
