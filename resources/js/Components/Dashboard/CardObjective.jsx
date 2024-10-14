import { Link } from "@inertiajs/react";

export default function CardObjective({ title, route, backgroundColor }) {
    const cardColor = backgroundColor ? backgroundColor : "bg-white";
    const textColor = backgroundColor ? "text-white" : "text-lf-blue";

    return (
        <Link href={route}>
            <div
                className={
                    "flex w-24 h-28 items-center justify-center rounded-2xl " +
                    cardColor
                }
                style={{ boxShadow: "3px 3px 2px #00000059" }}
            >
                <span className={"font-black text-sm " + textColor}>
                    {title}
                </span>
            </div>
        </Link>
    );
}
