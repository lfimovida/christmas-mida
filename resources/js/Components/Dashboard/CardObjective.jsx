import { Link } from "@inertiajs/react";

export default function CardObjective({ title, route }) {
    return (
        <Link href={route} className="w-full">
            <div
                className={
                    "flex w-full h-20 sm:w-24 sm:h-28 items-center justify-center rounded-2xl bg-white text-lf-orange hover:bg-lf-blue hover:text-white flex-shrink-0"
                }
                style={{ boxShadow: "3px 3px 2px #00000059" }}
            >
                <span className={"font-black text-xs sm:text-sm text-center px-1"}>
                    {title}
                </span>
            </div>
        </Link>
    );
}
