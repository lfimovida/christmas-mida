import { router } from "@inertiajs/react";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PoliciesStatusCounter from "@/Components/Dashboard/PoliciesStatusCounter";
import TeamMemberCarousel from "@/Components/Dashboard/TeamMemberCarousel";
import RankingTeam from "./RankingTeam";
import { format } from "date-fns";

/**
 * Wording for the picker, taken from the job title the members share.
 *
 * The same tab is the DE's consultants, the DDJ's directors and the CEO's
 * DE's / DDJ's / C's tabs, so the heading is derived from who is actually on
 * the rail rather than hard-coded per role.
 */
function pickerCopy(members) {
    const roles = new Set(members.map((member) => member.role).filter(Boolean));
    if (roles.size !== 1) {
        return {
            label: "Equipa",
            hint: "Seleciona o membro da equipa que queres analisar",
            searchPlaceholder: "Procura aqui um membro da equipa...",
        };
    }

    const role = [...roles][0];
    const lower = role.toLowerCase();

    return {
        label: "Equipa",
        hint: `Seleciona o ${lower} que queres analisar`,
        searchPlaceholder: `Procura aqui um ${lower}...`,
    };
}

export default function TeamDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);

    const members = resultados?.team?.members ?? [];
    const selectedMember = resultados?.team?.selected ?? null;
    const copy = pickerCopy(members);

    // The charts belong to whoever the carousel is pointing at, so they say so —
    // "Produção Pessoal" was left over from the personal tab and was wrong here
    // in both readings.
    const selectedName = members.find((member) => member.id === selectedMember)?.name;
    const productionSubject = selectedName ? `de ${selectedName}` : "da Equipa";

    // Every reload stays on the page we are on. This component backs four
    // different tabs (Equipa, DE's, DDJ's, C's) and a hard-coded
    // route('dashboard.team') used to bounce the CEO out of whichever one they
    // had open.
    const reload = (params) => {
        router.get(window.location.pathname, Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const handleDateRangeChange = (type, range) => {
        const params = new URLSearchParams(window.location.search);

        if (range && range.startDate && range.endDate) {
            const startDate = format(range.startDate, 'yyyy-MM-dd');
            const endDate = format(range.endDate, 'yyyy-MM-dd');

            // Set the appropriate parameter based on the type
            switch(type) {
                case 'policies':
                    params.set('team_policies_start_date', startDate);
                    params.set('team_policies_end_date', endDate);
                    break;
                case 'ranking':
                    params.set('team_ranking_start_date', startDate);
                    params.set('team_ranking_end_date', endDate);
                    break;
            }
        } else {
            // Remove parameters if range is cleared
            switch(type) {
                case 'policies':
                    params.delete('team_policies_start_date');
                    params.delete('team_policies_end_date');
                    break;
                case 'ranking':
                    params.delete('team_ranking_start_date');
                    params.delete('team_ranking_end_date');
                    break;
            }
        }

        reload(params);
    };

    const handleMemberSelect = (memberId) => {
        const params = new URLSearchParams(window.location.search);

        if (memberId === null) {
            params.delete('team_member');
        } else {
            params.set('team_member', memberId);
        }

        reload(params);
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <TeamMemberCarousel
                members={members}
                selected={selectedMember}
                onSelect={handleMemberSelect}
                label={copy.label}
                hint={copy.hint}
                searchPlaceholder={copy.searchPlaceholder}
            />

            <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col lg:flex-row gap-6 sm:gap-8 lg:gap-x-20">
                <div className="flex flex-col w-full lg:w-3/5 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="text-primary font-black text-lg sm:text-xl">
                            Apólices
                        </span>
                        <DateRangePicker 
                            onRangeSelect={(range) => handleDateRangeChange('policies', range)}
                            initialStartDate={urlParams.get('team_policies_start_date')}
                            initialEndDate={urlParams.get('team_policies_end_date')}
                        />
                    </div>
                    <div className="mt-5">
                        <PoliciesStatusCounter resultados={resultados} />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <ProductionChart
                            title={`Produção ${productionSubject}`}
                            inputData={resultados?.production?.insurance?.yearly || resultados?.production?.yearly || []}
                        />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <MonthlyProductionChart
                            title={`Produção ${productionSubject} Mensal`}
                            inputData={resultados?.production?.insurance?.monthly || resultados?.production?.monthly || []}
                        />
                    </div>
                </div>

                <div className="flex flex-col gap-y-6 sm:gap-y-8 md:gap-y-10 w-full lg:w-2/5 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="text-primary font-black text-lg sm:text-xl">
                            Ranking da equipa
                        </span>
                        <DateRangePicker 
                            onRangeSelect={(range) => handleDateRangeChange('ranking', range)}
                            initialStartDate={urlParams.get('team_ranking_start_date')}
                            initialEndDate={urlParams.get('team_ranking_end_date')}
                        />
                    </div>
                    <RankingTeam itens={resultados?.team?.ranking || []} />
                    <NavigatePerObjective />
                </div>
            </div>
        </div>
    );
}
