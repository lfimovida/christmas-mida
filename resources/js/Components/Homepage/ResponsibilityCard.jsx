import { Link } from "@inertiajs/react";

export default function ResponsibilityCard({ title, Icon, onClick, invertColors }) {
    const cardColor = invertColors ? 'bg-white' : "bg-lf-blue";
    const iconColor = invertColors ? 'text-lf-blue' : "text-white";
    const textColor = invertColors ? 'text-black' : "text-lf-blue";

    return (
        <Link href={onClick}>
            <div className="flex flex-col items-center space-y-2">
                <div className={"flex items-center justify-center w-48 h-48 rounded-xl cursor-pointer " + cardColor }>
                    <Icon className={"size-20 "+ iconColor} />
                </div>
                <span className={"text-xs text-center " + textColor}>
                    {title}
                </span>
            </div>
        </Link>
    );
}
