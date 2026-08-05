import TopWorker from "./TopWorker";
import UserAvatar from "../UserAvatar";
import { IoPerson, IoPeople } from "react-icons/io5";
import { FaInfoCircle } from "react-icons/fa";
import { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider } from "@/Components/ui/tooltip";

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
    // Doubles as the switch for "Ver mais rankings": it is only set when this
    // podium IS a peer group the ranking has a tab for — the viewer against
    // others at their level, which is exactly the longer list the ranking
    // shows. The Equipa tab's podium is not that: it ranks the carousel among
    // themselves, and in "Com equipa" by their structures' production, neither
    // of which the ranking can display. There the link promised "the same list,
    // longer" and delivered a different question, so it is not offered.
    const rankingTab = resultados?.topWorkers?.ranking_tab;
    // Only sent by tabs that can explain an empty funding podium; absent
    // elsewhere, in which case the extra line simply does not appear.
    const inProgress = resultados?.topWorkers?.funding_in_progress ?? 0;

    // On the Equipa tab the podium follows the "Individual / Com equipa" switch:
    // the same three faces, ranked either by their own sales or by what their
    // structures did — figures an order of magnitude apart. The switch is a
    // screenful away, so the podium repeats it here, in the same words and with
    // the same icon. Without it the numbers change and nothing on screen says
    // why. Absent on the Pessoal tab, where there is no such choice.
    //
    // Only NAMED when the switch exists: on a Diretor de Equipa's Equipa tab the
    // carousel is consultants, none of whom has a team, so the switch is not
    // offered and "Individual" would name a mode with nothing to switch to.
    const scope = resultados?.topWorkers?.scope;
    const scopeAvailable = resultados?.topWorkers?.scope_available ?? false;
    const ScopeIcon = scope === "team" ? IoPeople : IoPerson;

    // Insurance production of OTHER people at your own level is not shown.
    // RankingController applies the same rule ("Insurance rankings never expose
    // API values — names + position only") and the two screens cannot disagree
    // about the same three names: the ranking hid them while this podium spelt
    // them out. The Equipa tab is the exception, and deliberately so — there the
    // three are the viewer's own subordinates, whose API is already in the
    // counters on the same screen. Fundings are unaffected: the ranking shows
    // euros too.
    const hideValues = !isFunding && !scope;

    // The rule worth explaining everywhere: an empty podium usually means nobody
    // sold last month, not that something is broken. Both tabs get it; only the
    // Equipa tab has a carousel and a switch to describe.
    const hint = scope
        ? `Ordena as pessoas do carrossel pela produção do mês anterior.${
              scopeAvailable
                  ? ' Em "Com equipa", cada uma conta também com a produção da respetiva equipa.'
                  : ""
          } Só aparece quem teve produção nesse mês.`
        : "Compara a produção do mês anterior dentro do grupo indicado por baixo do título. Só aparece quem teve produção nesse mês.";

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
                        {scope && scopeAvailable && (
                            <span className="inline-flex items-center gap-1 mr-1 text-primary">
                                <ScopeIcon size={10} className="text-accent" />
                                {scope === "team" ? "Com equipa" : "Individual"}
                                <span className="text-gray-400">·</span>
                            </span>
                        )}
                        {scopeLabel ? `${scopeLabel} · mês anterior` : "mês anterior"}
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
                        {/* A funding top counts deeds, which are rare — so an
                            empty podium is the normal case even for a team with
                            credit under way. Saying how much is in flight stops
                            it reading as "nobody is doing anything". */}
                        {isFunding && inProgress > 0 && (
                            <p className="mt-1">
                                {inProgress === 1
                                    ? "Há 1 processo de crédito em curso, ainda por escriturar."
                                    : `Há ${inProgress} processos de crédito em curso, ainda por escriturar.`}
                            </p>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}
