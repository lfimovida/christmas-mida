export default function CheckBox({
    label,
    checked = false,
    styled = "default",
}) {
    const style = {
        default: {
            color: "text-white",
            bgColor: "bg-lf-light-blue",
            bgChecked: "checked:bg-lf-orange hover:bg-lf-orange text-lf-orange",
        },
        gray: {
            color: "text-black",
            bgColor: "bg-gray-300",
            bgChecked: "bg-gray-500",
        },
    };

    // Selecionar estilo com fallback
    const styleSelected = style[styled] || style.default;

    return (
        <div className="flex items-center space-x-2">
            <input
                type="checkbox"
                className={`border-none rounded w-6 h-6 ${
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
