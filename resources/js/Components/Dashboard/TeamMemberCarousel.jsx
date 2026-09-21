import { useMemo, useRef, useState } from "react";
import { IoIosArrowBack, IoIosArrowForward } from "react-icons/io";
import { IoPerson, IoPeople } from "react-icons/io5";
import { FiSearch } from "react-icons/fi";
import UserAvatar from "@/Components/UserAvatar";
import SegmentedToggle from "@/Components/Dashboard/SegmentedToggle";

/**
 * The team picker that opens the Equipa tab.
 *
 * It doubles as the tab's filter: "Todos" reports on the whole team, picking
 * someone narrows every block below to that person. Selection travels in the
 * query string (`team_member`) so the choice survives a refresh and can be
 * shared as a link.
 *
 * Scrolled rather than paged: the number of people varies from 2 to a few dozen
 * depending on who is looking, so a fixed page size would either clip a small
 * team or leave a large one with a lot of empty slots.
 */
export default function TeamMemberCarousel({
    members = [],
    selected = null,
    onSelect,
    label = "Equipas",
    hint = "Seleciona o membro da equipa que queres analisar",
    searchPlaceholder = "Procura aqui um membro da equipa...",
    emptyMessage = "Ainda não há ninguém para analisar aqui.",
    scope = "personal",
    scopeAvailable = false,
    // True when the lists opened from "Mais >>" are NARROWER than the counters
    // on this tab — see team.drilldown_limited in DashboardController. The
    // switch used to promise the opposite in writing; now the promise is only
    // made when it holds, and the exception is said out loud when it does not.
    drilldownLimited = false,
    onScopeChange,
}) {
    const [search, setSearch] = useState("");
    const trackRef = useRef(null);

    const visible = useMemo(() => {
        const term = search.trim().toLowerCase();
        if (!term) return members;
        return members.filter((member) =>
            member.name?.toLowerCase().includes(term)
        );
    }, [members, search]);

    const scrollBy = (direction) => {
        const track = trackRef.current;
        if (!track) return;
        // Roughly one card plus its gap, so a click advances by a whole card.
        track.scrollBy({ left: direction * 180, behavior: "smooth" });
    };

    // Nothing to pick from — say so rather than render an empty rail, which
    // reads as a broken component. The wording stays neutral about the cause:
    // this same tab is empty both when nobody reports to you and when nobody
    // below you holds the role the tab is about.
    if (members.length === 0) {
        return (
            <div className="w-full">
                <span className="text-primary font-black text-lg sm:text-xl">{label}</span>
                <p className="mt-2 text-sm text-neutral-500">
                    {emptyMessage}
                </p>
            </div>
        );
    }

    return (
        <div className="w-full">
            <div className="flex flex-col md:flex-row md:items-start md:justify-between gap-3">
                <div>
                    <span className="text-primary font-black text-lg sm:text-xl">{label}</span>
                    <p className="text-xs sm:text-sm text-neutral-500">{hint}</p>
                    {/* Said on arrival, not only on hover: the reader who
                        clicks "Mais >>" and lands on a shorter list needs the
                        explanation before the surprise, not after it. The
                        counter is the right number — the list is the one that
                        is short (LF-100264). */}
                    {drilldownLimited && (
                        <p className="mt-1 text-xs text-neutral-500">
                            As listas abertas em "Mais &gt;&gt;" mostram apenas os teus
                            subordinados diretos, por isso podem trazer menos do que os
                            cartões contam. Os números dos cartões são os corretos.
                        </p>
                    )}
                </div>

                <div className="flex flex-col sm:flex-row sm:items-center gap-3">
                    {/* Whether each card stands for the person or for the person
                        AND everyone under them. It lives here, on the rail it
                        changes, and the cards below answer it back: in "Com
                        equipa" each one shows how many people it is carrying. */}
                    {scopeAvailable && (
                        <SegmentedToggle
                            value={scope === "team" ? "team" : "personal"}
                            onChange={onScopeChange}
                            hintLabel="O que muda entre Individual e Com equipa"
                            options={[
                                {
                                    value: "personal",
                                    label: "Individual",
                                    Icon: IoPerson,
                                    title: "Considera apenas a produção de cada pessoa",
                                },
                                {
                                    value: "team",
                                    label: "Com equipa",
                                    Icon: IoPeople,
                                    title: "Inclui a produção da equipa de cada pessoa",
                                },
                            ]}
                            hint={
                                <>
                                    <strong>Individual</strong> — considera apenas a produção de
                                    cada pessoa.
                                    <br />
                                    <strong>Com equipa</strong> — inclui também a produção da
                                    respetiva equipa. Cada cartão indica quantas pessoas estão a ser
                                    somadas.
                                    <br />
                                    A opção aplica-se a todos os indicadores desta página.
                                    {drilldownLimited ? (
                                        <>
                                            {" "}
                                            <strong>Exceto</strong> as listas abertas em "Mais
                                            &gt;&gt;": essas mostram apenas os teus subordinados
                                            diretos, por isso podem abrir com menos apólices do que
                                            o cartão conta. É uma limitação conhecida (LF-100264);
                                            o número do cartão é o correto.
                                        </>
                                    ) : (
                                        " Aplica-se também às listas abertas em \"Mais >>\"."
                                    )}
                                </>
                            }
                        />
                    )}

                {/* Searching a handful of names is pointless; the box only earns
                    its place once the rail needs scrolling. */}
                {members.length > 4 && (
                    <div className="relative w-full md:w-72">
                        <input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={searchPlaceholder}
                            aria-label={searchPlaceholder}
                            className="w-full rounded-full border-neutral-200 bg-neutral-50 py-2 pl-4 pr-10 text-sm text-primary placeholder:text-neutral-400 focus:border-accent focus:ring-accent"
                        />
                        <FiSearch
                            className="pointer-events-none absolute right-4 top-1/2 -translate-y-1/2 text-accent"
                            size={16}
                        />
                    </div>
                )}
                </div>
            </div>

            <div className="mt-5 flex items-center gap-2">
                <button
                    type="button"
                    onClick={() => scrollBy(-1)}
                    aria-label="Ver membros anteriores"
                    className="hidden sm:flex shrink-0 h-8 w-8 items-center justify-center rounded-full text-accent hover:bg-accent-light/40 transition-colors"
                >
                    <IoIosArrowBack size={22} />
                </button>

                <div
                    ref={trackRef}
                    className="flex flex-1 gap-3 sm:gap-4 overflow-x-auto scroll-smooth pb-2 snap-x"
                >
                    <TeamMemberCard
                        name="Todos"
                        active={selected === null}
                        onClick={() => onSelect(null)}
                    />

                    {visible.map((member) => (
                        <TeamMemberCard
                            key={member.id}
                            name={member.name}
                            role={member.role}
                            photo={member.photo}
                            teamSize={scope === "team" ? member.team_size : null}
                            active={selected === member.id}
                            onClick={() => onSelect(member.id)}
                        />
                    ))}

                    {visible.length === 0 && (
                        <div className="flex items-center px-2 text-sm text-neutral-500">
                            Ninguém corresponde a "{search}".
                        </div>
                    )}
                </div>

                <button
                    type="button"
                    onClick={() => scrollBy(1)}
                    aria-label="Ver membros seguintes"
                    className="hidden sm:flex shrink-0 h-8 w-8 items-center justify-center rounded-full text-accent hover:bg-accent-light/40 transition-colors"
                >
                    <IoIosArrowForward size={22} />
                </button>
            </div>
        </div>
    );
}

function TeamMemberCard({ name, role, photo, teamSize = null, active, onClick }) {
    // The "Todos" card carries no person, so it centres its label instead of
    // reserving space for an avatar that will never arrive.
    const isEveryone = role === undefined && photo === undefined;

    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            className={`snap-start shrink-0 w-36 sm:w-40 rounded-2xl border-2 px-3 py-4 text-center transition-colors ${
                active
                    ? "border-accent bg-accent-light/30"
                    : "border-transparent bg-neutral-50 hover:bg-neutral-100"
            }`}
        >
            {isEveryone ? (
                <div className="flex h-full min-h-[7rem] items-center justify-center">
                    <span className="text-primary font-bold text-sm">{name}</span>
                </div>
            ) : (
                <div className="flex flex-col items-center gap-2">
                    <span className="text-primary font-bold text-xs leading-tight line-clamp-2 min-h-[2rem]">
                        {name}
                    </span>
                    {role && <span className="text-accent text-[11px] leading-none">{role}</span>}

                    <UserAvatar
                        photo={photo}
                        name={name}
                        size="w-16 h-16"
                        textClass="text-base"
                    />

                    {/* In "Com equipa" the card says how many people it is
                        carrying, so the switch above it does not have to be taken
                        on faith. A drawn "stack" of rings behind the avatar was
                        tried first and read as a rendering fault. */}
                    {teamSize > 0 && (
                        <span className="inline-flex items-center gap-1 rounded-full bg-accent-light/60 px-2 py-0.5 text-[10px] font-bold text-primary">
                            <IoPeople size={10} className="text-accent" />
                            +{teamSize} na equipa
                        </span>
                    )}
                </div>
            )}
        </button>
    );
}
