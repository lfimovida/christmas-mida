import { IoDocumentTextSharp } from "react-icons/io5";
import { FaInfoCircle } from "react-icons/fa";
import { Link } from "@inertiajs/react";
import { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider } from "@/Components/ui/tooltip";

/**
 * @param {string} hint - Optional explanation of which statuses/stages feed this
 *                        counter, shown in a tooltip next to the label.
 */
export default function PolicyStatusCounter({
    status,
    numberOfPolicies,
    plusHyperLinkRoute,
    Icon,
    hint,
}) {
    return (
        <div className="flex flex-col gap-1.5 min-w-0 w-full">
            <div className="flex justify-between items-center gap-2">
                <span className="flex items-center gap-1 min-w-0">
                    {/* truncate, not just nowrap. The label sits next to a fixed
                        20px icon in a track that shrinks with the column, and
                        nowrap alone let a long one slide UNDER the icon rather
                        than being clipped — "Descontinuad[✗]s". Measured at
                        1280: 23px of overlap on "Descontinuados", 31px on
                        "Recusados RGPD". An ellipsis says there is more; an
                        overlap just reads as broken. The full wording is always
                        in the ⓘ next to it. */}
                    <span className="text-xs sm:text-sm font-medium truncate" title={status}>{status}</span>
                    {hint && (
                        <TooltipProvider>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <button
                                        type="button"
                                        aria-label={`O que conta em "${status}"`}
                                        className="text-gray-400 hover:text-accent transition-colors flex-shrink-0"
                                        onClick={(e) => e.preventDefault()}
                                    >
                                        <FaInfoCircle size={12} />
                                    </button>
                                </TooltipTrigger>
                                <TooltipContent className="max-w-xs text-xs leading-relaxed">
                                    {hint}
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                    )}
                </span>
                <div className="flex-shrink-0">{Icon}</div>
            </div>
            <div className="h-0.5 w-full bg-primary"></div>
            <div className="flex items-center justify-between gap-2">
                {/* Gold, per the XD: the figure is the thing being read, and the
                    label above it already carries the black. */}
                <span className="text-accent text-2xl sm:text-3xl md:text-4xl font-black">
                    {numberOfPolicies}
                </span>

                {/* No route, no link. Some counters have no list that shows the
                    same thing — "Efetuadas" counts registered deeds and nothing
                    in the app lists those — and a link landing on a different
                    number reads as one of the two being wrong. */}
                {plusHyperLinkRoute && (
                    <Link href={plusHyperLinkRoute}>
                        <div
                            className="flex items-center gap-0.5 flex-shrink-0"
                        >
                            <span className="text-xs sm:text-sm whitespace-nowrap">{`Mais >>`}</span>
                            <IoDocumentTextSharp
                                className="size-4 sm:size-5 flex-shrink-0 text-primary"
                            />
                        </div>
                    </Link>
                )}
            </div>
        </div>
    );
}
