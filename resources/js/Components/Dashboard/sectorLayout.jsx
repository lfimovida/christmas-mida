import { useState } from "react";
import { router } from "@inertiajs/react";
import { FaShieldAlt, FaEuroSign } from "react-icons/fa";

/**
 * The two things the Pessoal and Equipa tabs now share: which business is on
 * screen, and how the two blocks of a row are separated.
 *
 * Both tabs used to show SEGUROS and FINANCIAMENTOS side by side; both now show
 * one at a time behind the same switch. Keeping the switch and the row layout
 * here is not tidiness — the URL bookkeeping below has a non-obvious Inertia
 * workaround that would not survive being retyped from memory in a second file.
 */

/**
 * Which business the tab is showing.
 *
 * The values are the BusinessSector slugs the backend already uses, so the URL
 * does not invent a third name for the same two things.
 */
export const SECTOR_PARAM = "sector";
export const SECTOR_INSURANCES = "insurances";
export const SECTOR_FUNDINGS = "fundings";

export const SECTOR_OPTIONS = [
    { value: SECTOR_INSURANCES, label: "Seguros", Icon: FaShieldAlt, title: "Apólices, propostas e produção de seguros" },
    { value: SECTOR_FUNDINGS, label: "Financiamentos", Icon: FaEuroSign, title: "Escrituras, intermediação e produção de financiamentos" },
];

/**
 * The sector on screen, kept in the address bar.
 *
 * Read from the URL so a reload, a bookmark, or Back from one of the "Mais >>"
 * lists returns to the sector you were on. Anything unrecognised falls back to
 * seguros rather than rendering an empty tab.
 *
 * The change is written straight into the address bar instead of through a
 * visit: both sectors already travel inside `resultados`, so a round trip would
 * buy nothing and cost a flicker on every click. replaceState and not pushState
 * because Back should leave the dashboard, not walk backwards through toggle
 * clicks. Absent means seguros, mirroring how `period` is only in the URL when
 * it is not the default.
 *
 * `router.page.url` has to move with it. Inertia re-writes the address bar from
 * its own copy of the URL on every scroll — handleScrollEvent →
 * saveScrollPositions → replaceState(page) — so touching only window.history
 * left the parameter to be wiped a second later, and Back restored the
 * sector-less URL. Undocumented property, but it is the same bookkeeping Inertia
 * does to itself; guarded so a future rename degrades to "the toggle stops
 * surviving reloads" rather than to a crash.
 */
export function useSector() {
    const [sector, setSector] = useState(() =>
        new URLSearchParams(window.location.search).get(SECTOR_PARAM) === SECTOR_FUNDINGS
            ? SECTOR_FUNDINGS
            : SECTOR_INSURANCES
    );

    const changeSector = (value) => {
        setSector(value);

        const params = new URLSearchParams(window.location.search);
        if (value === SECTOR_FUNDINGS) {
            params.set(SECTOR_PARAM, value);
        } else {
            params.delete(SECTOR_PARAM);
        }

        const query = params.toString();
        const url = query ? `${window.location.pathname}?${query}` : window.location.pathname;

        if (router.page) {
            router.page.url = url;
        }
        window.history.replaceState({ ...window.history.state, url }, '', url);
    };

    return [sector, changeSector];
}

/**
 * One row of a tab: two blocks side by side, with a real gutter between them.
 *
 * They used to be `lg:grid-cols-2 lg:gap-x-5`, which left exactly 20px between
 * the columns — the same 20px that separates two counters INSIDE a block.
 * Measured on screen: four counters, four identical 265px boxes, three
 * identical 20px gaps, so nothing said that "Ativas"/"Canceladas" belong to
 * Apólices and "Recusadas"/"Pendentes" to Propostas. Financiamentos was worse:
 * Escrituras' three and Intermediação's first three made one uniform strip of
 * six, and the block boundary fell in the middle of it.
 *
 * So the gutter is now several times the gap inside a block, which lets
 * proximity group the counters correctly on its own, and a hairline states the
 * break instead of leaving it implied. The rule is its own grid track rather
 * than a border on the second block: that keeps both blocks exactly the same
 * width, which a border-left plus padding would not.
 */
export function TwoColumns({ children, rule = true }) {
    const [left, right] = children;

    return (
        <div className="flex flex-col gap-8 sm:gap-10 lg:grid lg:grid-cols-[minmax(0,1fr)_1px_minmax(0,1fr)] lg:gap-x-8 xl:gap-x-10 lg:gap-y-0 lg:items-start">
            {left}
            {/* Decorative: the grouping it marks is already carried by the two
                headings, so it stays out of the accessibility tree. */}
            <div
                className={`hidden lg:block self-stretch w-px ${rule ? "bg-neutral-100" : ""}`}
                aria-hidden="true"
            />
            {right}
        </div>
    );
}
