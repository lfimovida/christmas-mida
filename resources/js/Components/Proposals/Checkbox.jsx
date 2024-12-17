export default function CheckBox({ label, checked = false, styled = "default" }) {
    const style = {
        default: {
            color: "text-white",
            bgColor: "bg-lf-light-blue",
            bgChecked: "bg-lf-orange",
        },
        gray: {
            color: "text-black",
            bgColor: "bg-gray-300",
            bgChecked: "bg-gray-500",
        },
    };

    console.log(styled)

    // Selecionar estilo com fallback
    const styleSelected = style[styled] || style.default;

    return (
        <label className="flex items-center space-x-2">
            {/* Checkbox */}
            <div
                className={`w-6 h-6 rounded-lg flex items-center justify-center ${checked ? styleSelected.bgChecked : styleSelected.bgColor
                    }`}
            >
                {checked && <span className="text-white font-bold text-sm">X</span>}
            </div>

            {/* Texto */}
            <span className={styleSelected.color}>{label}</span>
        </label>
    );
}
