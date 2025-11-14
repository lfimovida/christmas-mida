import { Link } from "@inertiajs/react";

export default function CardObjective({ title, route, backgroundColor, fullHeight = false }) {
    return (
        <Link href={route} className={fullHeight ? "w-full h-full" : "w-full"}>
            <div
                className={
                    `flex w-full ${fullHeight ? 'h-full min-h-[7rem] sm:min-h-[8rem] xl:min-h-0' : 'h-20 sm:w-24 sm:h-28'} items-center justify-center rounded-2xl bg-white text-lf-orange hover:bg-lf-blue hover:text-white flex-shrink-0 ${backgroundColor || ''}`
                }
                style={{ boxShadow: "3px 3px 2px #00000059" }}
            >
                <span className={"font-black text-xs sm:text-sm text-center px-1 break-words"}>
                    {title}
                </span>
            </div>
        </Link>
    );
}
