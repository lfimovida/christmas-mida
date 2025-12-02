import { Link } from "@inertiajs/react";

export default function NavButton({ label, path, reference, params = {}, active = false }) {
    return (
        <Link href={route(path, params)} method="get" preserveScroll>
            <div
                className={`
            cursor-pointer py-2 sm:py-3 text-xs sm:text-xs px-4 sm:px-10 flex justify-center
            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none
            sm:ml-4 flex-shrink-0
            ${active ? "bg-white font-black" : "bg-primary-light"}
            text-primary whitespace-nowrap
        `}
            >
                {label}
            </div>
        </Link>
    );
}
