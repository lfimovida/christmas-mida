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
                    <span className="text-xs sm:text-sm font-medium whitespace-nowrap">{status}</span>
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
                <span className="text-primary text-xl sm:text-2xl md:text-3xl font-black">
                    {numberOfPolicies}
                </span>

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
            </div>
        </div>
    );
}
