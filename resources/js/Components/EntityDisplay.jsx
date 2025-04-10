import { HiFolder } from "react-icons/hi2";

export default function EntityDisplay({
    id,
    statusColor,
    onClick,
    defaultColor = "#00A4DF",
    ...props
}) {
    return (
        <div
            className="relative flex flex-col items-center cursor-pointer "
            {...props}
            onClick={onClick}
        >
            <HiFolder color={defaultColor} size="80" />
            <span
                className={
                    "absolute top-1 right-10 w-4 h-4 rounded-full border-2 border-white " +
                    statusColor
                }
            ></span>
            <span className="mt-1 text-xs">{"Nº" + id}</span>
        </div>
    );
}
