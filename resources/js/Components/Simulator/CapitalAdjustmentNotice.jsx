import React from "react";

/**
 * LF-1154 — the insurer quoted a different capital from the one the visitor
 * asked for (Vida Pleno raises anything below the product minimum; the
 * Vida Habitação projection can do the same). The page used to show the
 * adjusted number as if it were the request. The server compares the two
 * and sends `capital_adjustment: { requested, applied, message }`; this
 * renders that message on the results, above the figures it explains.
 */
export default function CapitalAdjustmentNotice({ adjustment, className = "" }) {
    if (!adjustment || !adjustment.message) {
        return null;
    }

    return (
        <div
            role="status"
            data-testid="capital-adjustment-notice"
            className={`rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 ${className}`}
        >
            <p className="font-semibold mb-1">Capital ajustado pela seguradora</p>
            <p>{adjustment.message}</p>
        </div>
    );
}
