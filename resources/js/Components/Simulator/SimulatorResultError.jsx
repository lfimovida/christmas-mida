import React from "react";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";

/**
 * What the results slot shows when the insurer's API fails (LF-100172 review).
 *
 * It is the skeleton itself with the "unavailable" panel laid over the card
 * shapes: same wrapper, same cards, same height — so the slot the user was
 * just scrolled to does not change size at all. (The first version was a
 * separate box with a 70 vh minimum height; measured on the stagings on 05/09 it was
 * 537 px against the skeleton's 768–1176 px, the footer entered the viewport
 * and CLS reached 0.142 on Acidentes Pessoais.)
 *
 * Pass exactly the props you pass to <SimulatorResultSkeleton> in the same
 * slot (`cards`, `variant`, `align`, `wrapperClassName`, `headingClassName`).
 */
export default function SimulatorResultError({
    message = "Não foi possível obter os dados da simulação. Por favor, tente novamente.",
    contact = null,
    ...skeletonProps
}) {
    return <SimulatorResultSkeleton {...skeletonProps} error={message} contact={contact} />;
}
