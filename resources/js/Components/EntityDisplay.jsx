import { HiFolder } from "react-icons/hi2";

export default function EntityDisplay({
    id,
    statusColor,
    onClick,
    defaultColor,
    colorClass,
    ...props
}) {
    // Use colorClass if provided, otherwise fall back to defaultColor
    const iconProps = colorClass
        ? { className: colorClass, size: "80" }
        : { color: defaultColor || "#333333", size: "80" };

    return (
        <div
            className="relative flex flex-col items-center cursor-pointer "
            {...props}
            onClick={onClick}
        >
            <HiFolder {...iconProps} />
            <span
                className={
                    "absolute top-1 right-10 w-4 h-4 rounded-full border-2 border-white " +
                    statusColor
                }
            ></span>
            <span className="mt-1 text-[10px] max-w-[80px] truncate" title={"Nº" + id}>
                {"Nº" + id}
            </span>
        </div>
    );
}
