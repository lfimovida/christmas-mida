import TopWorker from "./TopWorker";
import UserAvatar from "../UserAvatar";
import { FaInfoCircle } from "react-icons/fa";
import { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider } from "@/Components/ui/tooltip";

/**
 * The Pessoal tab's podium: the viewer against their peers at the same level,
 * nationally. A competition the viewer may place in.
 *
 * The Equipa tab used to render this same component over the viewer's own
 * subordinates, which is a different question wearing the same clothes — see
 * TeamProduction, which now owns that side.
 */
export default function TopWorkers({ type, resultados }) {
    // Get top workers data based on type
    const topWorkersData = resultados?.topWorkers?.[type.toLowerCase()] || [];
    // Insurance production is measured in API, funding production in euros.
    const isFunding = type === "Financiamentos";
    const unit = isFunding ? "€" : "API";

    // These blocks show the PREVIOUS month, so "Ver mais rankings" has to open
    // the ranking on that same month and sector — otherwise the user lands on
    // the current month (often still empty) and on the wrong sector tab.
    const now = new Date();
    const previousMonth = now.getMonth() === 0 ? 12 : now.getMonth();
    const previousMonthYear = now.getMonth() === 0 ? now.getFullYear() - 1 : now.getFullYear();

    // Which peer group the viewer is being compared against — depends on their
    // role, since this tab is shared by consultants, DE, DDJ and top roles.
    const scopeLabel = resultados?.topWorkers?.scope_label;
    // Which ranking tab "Ver mais rankings" should open — the longer version of
    // this very list.
    const rankingTab = resultados?.topWorkers?.ranking_tab;

    // This podium always ranks people on their OWN sales, and
    // nothing on screen said so: the subtitle names the peer group ("Diretores
    // de Equipa") and the ⓘ said "a produção", which for a director reads as
    // their team's. Meanwhile the ranking defaults to "estrutura" for the same
    // people, so a Diretor de Equipa saw himself 3rd here and absent there.
    //
    // Said only where the two bases can differ (basis_matters) — a consultant is
    // never summed, so for them it would name a distinction with no other side.
    const basisMatters = resultados?.topWorkers?.basis_matters ?? false;

    // Insurance production of OTHER people at your own level is not shown.
    // RankingController applies the same rule ("Insurance rankings never expose
    // API values — names + position only") and the two screens cannot disagree
    // about the same three names: the ranking hid them while this podium spelt
    // them out. Fundings are unaffected: the ranking shows euros too.
    const hideValues = !isFunding;

    // An empty podium usually means nobody sold last month, not that something
    // is broken.
    const hint = `Compara a produção do mês anterior dentro do grupo indicado por baixo do título.${
        basisMatters
            ? " Conta só o que cada pessoa vendeu; a produção das equipas não entra."
            : ""
    }${
        basisMatters && rankingTab
            ? " No Ranking Nacional podes ver a mesma lista por estrutura."
            : ""
    } Só aparece quem teve produção nesse mês.`;

    // basis=individual because this podium ranks the viewer on their OWN sales.
    // The ranking defaults to "estrutura" for the director tabs — a director's
    // place is their team's place — and without saying which basis we want, a
    // Diretor de Equipa saw himself 3rd here and 5th there.
    const rankingUrl = rankingTab
        ? route("ranking.index", {
              sector: isFunding ? "fundings" : "insurances",
              month: previousMonth,
              year: previousMonthYear,
              tab: rankingTab,
              basis: "individual",
          })
        : null;

    return (
        <div>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                <span className="text-primary font-black text-lg sm:text-xl">
                    <span className="inline-flex items-center gap-1.5">
                        Top 3 {type}
                        {hint && (
                            <TooltipProvider>
                                <Tooltip>
                                    <TooltipTrigger asChild>
                                        <button
                                            type="button"
                                            aria-label="Como é feito este top"
                                            className="text-gray-400 hover:text-accent transition-colors"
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
                    <span className="block text-[11px] font-medium text-gray-400">
                        {[
                            scopeLabel,
                            basisMatters ? "produção individual" : null,
                            "mês anterior",
                        ]
                            .filter(Boolean)
                            .join(" · ")}
                    </span>
                </span>
                {rankingUrl && (
                    <a href={rankingUrl} className="text-xs cursor-pointer hover:text-accent">{`Ver mais rankings >>`}</a>
                )}
            </div>
            <div className="mt-5 flex flex-wrap justify-start gap-2 sm:gap-3 md:gap-4">
                {topWorkersData.length > 0 ? (
                    topWorkersData.slice(0, 3).map((worker, index) => (
                        <TopWorker
                            key={index}
                            name={worker.name || "Nome Apelido"}
                            value={worker.value || 0}
                            unit={unit}
                            hideValue={hideValues}
                            position={index + 1}
                            Avatar={
                                <UserAvatar
                                    photo={worker.avatar}
                                    name={worker.name}
                                    size="w-14 h-14 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24"
                                    textClass="text-lg sm:text-xl md:text-2xl"
                                />
                            }
                        />
                    ))
                ) : (
                    // An empty podium says so. It used to render three blank
                    // TopWorkers, which fell back to the component's mock name
                    // and value and looked like a real ranking.
                    <div className="text-sm text-gray-400">
                        <p>
                            Ainda não há produção de {isFunding ? "financiamentos" : "seguros"} no
                            mês anterior para construir este top.
                        </p>
                    </div>
                )}
            </div>
        </div>
    );
}
