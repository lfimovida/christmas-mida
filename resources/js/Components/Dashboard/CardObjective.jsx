import { Link } from "@inertiajs/react";

export default function CardObjective({ title, route }) {
    return (
        <Link href={route}>
            <div
                className={
                    "flex w-24 h-28 items-center justify-center rounded-2xl bg-white text-lf-orange hover:bg-lf-blue hover:text-white "
                }
                style={{ boxShadow: "3px 3px 2px #00000059" }}
            >
                <span className={"font-black text-sm text-center"}>
                    {title}
                </span>
            </div>
        </Link>
    );
}
