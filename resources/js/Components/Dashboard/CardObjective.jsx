import { Link } from "@inertiajs/react";

export default function CardObjective({ title, route, backgroundColor, fullHeight = false }) {
    return (
        // w-full only on mobile, where the card fills its grid cell. From sm
        // up the link must hug the fixed-width box: at w-full six links split
        // the desktop row into six equal slices with each box stuck to the
        // LEFT of its slice — which read as a dead gap after the last card
        // instead of an even spread.
        <Link href={route} className={fullHeight ? "w-full h-full" : "w-full sm:w-auto"}>
            {/* shadow-md, not the legacy hard "3px 3px 2px #00000059": that one
                has almost no blur, so on a light background it rendered as a
                dark smear glued to two edges of the card instead of elevation. */}
            <div
                className={
                    `flex w-full ${fullHeight ? 'h-full min-h-[7rem] sm:min-h-[8rem] xl:min-h-0' : 'h-20 sm:w-24 sm:h-28'} items-center justify-center rounded-2xl bg-white text-accent-ink hover:bg-primary hover:text-white hover:shadow-lg flex-shrink-0 shadow-sm transition-shadow ${backgroundColor || ''}`
                }
            >
                <span className={"font-black text-xs sm:text-sm text-center px-1 break-words"}>
                    {title}
                </span>
            </div>
        </Link>
    );
}
