import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ConsultantDashboard from "@/Components/Dashboard/Consultant";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import AnalisePerformancePessoal from "@/Components/PerformanceAnalysis/Display";
import NavButton from "@/Components/Dashboard/NavButton";
import TeamList from "@/Components/PerformanceAnalysis/TeamList";

export default function AnalisePerfromanceConsultant({ 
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
    teamObjectives = { api: 0, rgpds: 0, member_count: 0, submitted_count: 0 },
    monthlyComparison = { api_variance: 0, rgpds_variance: 0 },
    selectedMember = null,
    selectedMemberPerformance = null,
    userRole,
    includeDirector = false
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
                    includeDirector={includeDirector}
                    directorPerformance={currentAnalysis}
                    directorUser={auth?.user}
                />
            ) : (
                <AnalisePerformancePessoal 
                    team={false} 
                    currentAnalysis={currentAnalysis}
                    currentMonth={currentMonth}
                    currentYear={currentYear}
                    readonly={readonly}
                    isHistorical={isHistorical}
                />
            )}
        </AnalisePerformanceLayout>
    );
}
