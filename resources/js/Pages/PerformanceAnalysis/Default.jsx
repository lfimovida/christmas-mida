import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import PerformanceAnalysis from "@/Components/PerformanceAnalysis/Display";
import NavButton from "@/Components/Dashboard/NavButton";
import TeamList from "@/Components/PerformanceAnalysis/TeamList";

export default function AnalisePerfromanceDefault({ 
    auth, 
    reference, 
    currentAnalysis, 
    currentMonth, 
    currentYear, 
    readonly = false, 
    isHistorical = false,
    // Team data for EQUIPA tab
    teamMembers = [],
    topPerformers = [],
    teamObjectives = { api: 0, rgpds: 0, recruitment: 0 },
    monthlyComparison = { api_variance: 0, rgpds_variance: 0 },
    selectedMember = null,
    selectedMemberPerformance = null,
    userRole
}) {
    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            <div className="flex justify-end">
                <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'team'} />
                <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
            </div>

            {reference === 'team' ? (
                <TeamList
                    teamMembers={teamMembers}
                    topPerformers={topPerformers}
                    teamObjectives={teamObjectives}
                    monthlyComparison={monthlyComparison}
                    selectedMember={selectedMember}
                    selectedMemberPerformance={selectedMemberPerformance}
                    currentYear={currentYear}
                    currentMonth={currentMonth}
                    userRole={userRole}
                    auth={auth}
                    reference={reference}
                />
            ) : (
                <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
                    <PerformanceAnalysis
                        team={false}
                        currentAnalysis={currentAnalysis}
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                        readonly={readonly}
                        isHistorical={isHistorical}
                    />
                </div>
            )}
        </AnalisePerformanceLayout>
    );
}
