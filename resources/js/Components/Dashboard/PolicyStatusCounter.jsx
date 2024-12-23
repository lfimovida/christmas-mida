import { IoDocumentTextSharp } from "react-icons/io5";
import { Link } from "@inertiajs/react";

export default function PolicyStatusCounter({
    status,
    numberOfPolicies,
    plusHyperLinkRoute,
    Icon,
}) {
    return (
        <div className="flex flex-col gap-1">
            <div className="flex justify-between items-center">
                <span className="text-sm">{status}</span>
                {Icon}
            </div>
            <div className="size-0.5 w-full bg-lf-blue"></div>
            <div className="flex items-center justify-between">
                <span className="text-lf-orange text-3xl font-black">
                    {numberOfPolicies}
                </span>

                <Link href={plusHyperLinkRoute}>
                    <div
                        className="flex items-center gap-0.5"
                    >
                        <span className="p-1" style={{ fontSize: 10 }}>{`Mais >>`}</span>
                        <IoDocumentTextSharp
                            color="#00A4DF"
                            className="size-5"
                        />
                    </div>
                </Link>
            </div>
        </div>
    );
}
