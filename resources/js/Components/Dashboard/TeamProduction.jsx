import UserAvatar from "../UserAvatar";
import { IoPerson, IoPeople } from "react-icons/io5";
import { FaInfoCircle } from "react-icons/fa";
import { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider } from "@/Components/ui/tooltip";

/**
 * The team, ordered by production — a sub-section of the counter block it lives
 * in (Apólices on the insurance side, Escrituras on the funding side).
 *
 * It started as a "Top 3" podium, the same component the Pessoal tab uses. The
 * two look alike and are not alike: there the podium is a competition between
 * the viewer and their peers nationally, and the viewer may place in it. Here
 * the faces are the viewer's own carousel and the viewer is never among them —
 * "who on my team is producing", a management question. The top-3 framing also
 * did not survive the real scale: the largest team is 7 people, three of the
 * four are 2–3, and over the last twelve months that podium held fewer than
 * three names in ten of them.
 *
 * It used to sit INSIDE its counter block, directly under the date picker that
 * drives it — it sums exactly the rows that block's counter counts and obeys
 * that block's picker, not the page scope. Two things were true then: as a
 * section of its own it had to spell the window out in a subtitle, and with
 * both sectors on screen at once two identically titled lists covered different
 * windows.
 *
 * The sector switch retired the second problem — one sector shows at a time, so
 * there is only ever one of these on screen — and the list moved out to sit
 * beside the production chart. The first problem is real again and is paid for
 * here: `periodLabel` names the window, because from the chart row nothing else
 * says whether it follows the first block's picker or the second's (it is the
 * first).
 */
export default function TeamProduction({ type, resultados, periodLabel }) {
    const sector = type.toLowerCase();
    const rows = resultados?.teamProduction?.[sector] ?? [];

    // Insurance production is measured in API, funding production in euros.
    const isFunding = type === "Financiamentos";
    const unit = isFunding ? "€" : "API";

    const idle = resultados?.teamProduction?.idle?.[sector] ?? 0;

    // What to call these people. The plural is worked out server-side
    // (Portuguese plurals are not a suffix rule: "diretor distrital júnior"
    // pluralises in two words); the singular is the role label the carousel
    // cards already show. Both fall back to something neutral on a mixed group.
    const members = resultados?.team?.members ?? [];
    const roles = new Set(members.map((member) => member.role).filter(Boolean));
    const memberPlural = resultados?.team?.members_noun ?? "membros da equipa";
    const memberSingular = roles.size === 1 ? [...roles][0].toLowerCase() : "pessoa";

    // Only sent by the funding side; explains an empty list without implying the
    // team is idle.
    const inProgress = resultados?.teamProduction?.funding_in_progress ?? 0;

    // Mirrors the "Individual / Com equipa" switch at the top of the tab, in the
    // same words and with the same icon — in "Com equipa" each row stands for a
    // whole structure and the figures jump an order of magnitude. Named only
    // when the switch is on screen: on a Diretor de Equipa's tab the carousel is
    // consultants, none of whom has a team, so there is nothing to switch to.
    const scope = resultados?.teamProduction?.scope;
    const scopeAvailable = resultados?.teamProduction?.scope_available ?? false;
    const ScopeIcon = scope === "team" ? IoPeople : IoPerson;

    // Which counter block this breaks down. Standing on its own beside the
    // chart, it has to name the block by hand — it is no longer sitting under
    // that block's heading.
    const sourceBlock = isFunding ? "Escrituras" : "Apólices";

    const hint = `Reparte a produção de «${sourceBlock}» pelas pessoas do carrossel, da maior para a menor. Segue o período escolhido nesse bloco, não o da página.${
        scopeAvailable
            ? ' Em "Com equipa", cada pessoa conta também com a produção da respetiva equipa.'
            : ""
    }`;

    return (
        <div>
            <div className="flex items-center gap-1.5">
                {/* Now a section title in its own right: it no longer has the
                    counter block's heading directly above it to borrow from. */}
                <span className="text-primary font-bold text-sm sm:text-base">
                    Produção por {memberSingular}
                </span>
                <TooltipProvider>
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <button
                                type="button"
                                aria-label="Como é feita esta lista"
                                className="text-gray-400 hover:text-accent transition-colors shrink-0"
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
                {scope && scopeAvailable && (
                    <span className="ml-auto inline-flex items-center gap-1 text-[11px] font-medium text-primary shrink-0">
                        <ScopeIcon size={10} className="text-accent" />
                        {scope === "team" ? "Com equipa" : "Individual"}
                    </span>
                )}
            </div>

            {/* The window this covers. Says the block by name because the two
                blocks of a sector have independent pickers and this one follows
                only the first. */}
            {periodLabel && (
                <span className="mt-0.5 block text-xs text-gray-500">
                    {sourceBlock} · {periodLabel}
                </span>
            )}

            <div className="mt-3">
                {rows.length > 0 ? (
                    <ol className="flex flex-col">
                        {rows.map((row, index) => (
                            <li
                                key={`${row.name}-${index}`}
                                className="flex items-center gap-2 sm:gap-3 py-2 border-b border-gray-100 last:border-b-0"
                            >
                                <span className="w-4 shrink-0 text-xs font-bold text-gray-400 tabular-nums">
                                    {index + 1}
                                </span>
                                <UserAvatar
                                    photo={row.avatar}
                                    name={row.name}
                                    size="w-8 h-8 shrink-0"
                                    textClass="text-[11px]"
                                />
                                {/* min-w-0 lets the name truncate instead of
                                    pushing the value out of the column: at lg
                                    each column is only half the page. */}
                                <span className="min-w-0 flex-1 text-xs sm:text-sm text-primary font-semibold truncate">
                                    {row.name}
                                </span>
                                <span className="shrink-0 text-xs sm:text-sm font-bold text-accent tabular-nums whitespace-nowrap">
                                    {(row.value ?? 0).toLocaleString("de-DE", {
                                        minimumFractionDigits: 2,
                                        maximumFractionDigits: 2,
                                    })}{" "}
                                    {unit}
                                </span>
                            </li>
                        ))}
                    </ol>
                ) : (
                    <p className="text-xs text-gray-400">
                        Ninguém da equipa registou produção neste período.
                    </p>
                )}

                {/* The quiet ones are counted, not listed — otherwise a team of
                    seven with one producer is six rows of 0,00 and one number
                    that matters. Says why the list is short before saying who is
                    missing; the team's size is already in the carousel above. */}
                {idle > 0 && rows.length > 0 && (
                    <p className="mt-3 text-xs text-gray-400">
                        Esta lista mostra apenas quem produziu.{" "}
                        {idle === 1
                            ? `Outro ${memberSingular} não teve produção neste período.`
                            : `Outros ${idle} ${memberPlural} não tiveram produção neste período.`}
                    </p>
                )}

                {/* Deeds are rare, so an empty funding list is the normal case
                    even for a team with credit under way. Saying how much is in
                    flight stops it reading as "nobody is doing anything". */}
                {isFunding && inProgress > 0 && rows.length === 0 && (
                    <p className="mt-1 text-xs text-gray-400">
                        {inProgress === 1
                            ? "Há 1 processo de crédito em curso, ainda por escriturar."
                            : `Há ${inProgress} processos de crédito em curso, ainda por escriturar.`}
                    </p>
                )}
            </div>
        </div>
    );
}
