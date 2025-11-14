import { IoDocumentTextSharp } from "react-icons/io5";
import { Link } from "@inertiajs/react";

export default function PolicyStatusCounter({
    status,
    numberOfPolicies,
    plusHyperLinkRoute,
    Icon,
}) {
    return (
        <div className="flex flex-col gap-1.5 min-w-0 w-full">
            <div className="flex justify-between items-center gap-2">
                <span className="text-xs sm:text-sm font-medium whitespace-nowrap">{status}</span>
                <div className="flex-shrink-0">{Icon}</div>
            </div>
            <div className="h-0.5 w-full bg-lf-blue"></div>
            <div className="flex items-center justify-between gap-2">
                <span className="text-lf-orange text-xl sm:text-2xl md:text-3xl font-black">
                    {numberOfPolicies}
                </span>

                <Link href={plusHyperLinkRoute}>
                    <div
                        className="flex items-center gap-0.5 flex-shrink-0"
                    >
                        <span className="text-xs sm:text-sm whitespace-nowrap">{`Mais >>`}</span>
                        <IoDocumentTextSharp
                            color="#00A4DF"
                            className="size-4 sm:size-5 flex-shrink-0"
                        />
                    </div>
                </Link>
            </div>
        </div>
    );
}
