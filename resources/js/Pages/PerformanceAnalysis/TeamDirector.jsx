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
    includeDirector = false,
    globalTopPerformers = null,
    isViewingAsSupervisor = false
}) {
    return (
        <AnalisePerformanceLayout auth={auth} news={true}>

            <div className="flex justify-end">
                <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'team'} />
                <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
            </div>

            {reference === 'team' ? (
                selectedMember ? (
                    (() => {
                        // Determine the director of the selected member (if member is a director, it's themself)
                        const directorId = selectedMember.role_name === 'TeamDirector' ? selectedMember.id : selectedMember.supervisor_id;
                        const director = teamMembers.find(m => m.id === directorId);
                        const directorPerf = director?.current_performance || null;

                        // Consultants under this director
                        const directorConsultants = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === directorId);
                        const submittedConsultants = directorConsultants.filter(c => !!c.current_performance);

                        // Objectives limited to this team (consultants only)
                        const scopedObjectives = {
                            api: submittedConsultants.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0),
                            rgpds: submittedConsultants.reduce((sum, c) => sum + (parseInt(c.current_performance?.rgpds) || 0), 0),
                            member_count: directorConsultants.length,
                            submitted_count: submittedConsultants.length,
                        };

                        // Build Top 3: TOP 3 CONSULTORES - use global top performers (all consultants from platform)
                        const scopedTop = globalTopPerformers ? globalTopPerformers.map(performer => ({
                            id: performer.id,
                            api: parseFloat(performer.api) || 0,
                            user: { id: performer.user.id, name: performer.user.name }
                        })) : [];

                        const scopedMonthly = { api_variance: 0, rgpds_variance: 0 };

                        return (
                            <TeamList
                                teamMembers={teamMembers}
                                topPerformers={scopedTop}
                                teamObjectives={scopedObjectives}
                                monthlyComparison={scopedMonthly}
                                selectedMember={selectedMember}
                                selectedMemberPerformance={selectedMemberPerformance}
                                currentYear={currentYear}
                                currentMonth={currentMonth}
                                userRole={userRole}
                                showConsultantsTop3={true}
                                isViewingAsSupervisor={isViewingAsSupervisor}
                            />
                        );
                    })()
                ) : (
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
                        isViewingAsSupervisor={isViewingAsSupervisor}
                    />
                )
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
