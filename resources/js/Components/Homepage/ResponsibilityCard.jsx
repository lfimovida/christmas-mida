import { Link } from "@inertiajs/react";

export default function ResponsibilityCard({ title, Icon, onClick, invertColors }) {
    const cardColor = invertColors ? 'bg-white' : "bg-lf-blue";
    const iconColor = invertColors ? 'text-lf-blue' : "text-white";
    const textColor = invertColors ? 'text-black' : "text-lf-blue";

    return (
        <Link href={onClick}>
            <div className="flex flex-col items-center space-y-2 w-[140px] sm:w-[160px] md:w-[180px] lg:w-[192px] flex-shrink-0">
                <div className={`flex items-center justify-center w-full aspect-square rounded-xl cursor-pointer transition-transform hover:scale-105 ${cardColor}`}>
                    <Icon className={`w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 ${iconColor}`} />
                </div>
                <span className={`text-[10px] sm:text-xs text-center leading-tight px-1 ${textColor}`}>
                    {title}
                </span>
            </div>
        </Link>
    );
}
