import { Link } from "@inertiajs/react";

export default function ResponsibilitiesCard({ title, Icon, onClick }) {
    return (
        <Link href={onClick}>
            <div className="flex flex-col items-center space-y-2">
                <div className="flex items-center justify-center bg-lf-blue w-32 h-32 text-white rounded-xl cursor-pointer">
                    <Icon className="size-20" />
                </div>
                <span className="text-lf-blue text-xs text-center">
                    {title}
                </span>
            </div>
        </Link>
    );
}
