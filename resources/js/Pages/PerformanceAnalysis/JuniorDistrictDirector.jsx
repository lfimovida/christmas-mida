import React from "react";
import { router } from "@inertiajs/react";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import TeamList from "@/Components/PerformanceAnalysis/TeamList";
import NavButton from "@/Components/Dashboard/NavButton";
import TeamMemberCard from "@/Components/PerformanceAnalysis/TeamMemberCard";
import AnalisePerformancePessoal from "@/Components/PerformanceAnalysis/Display";

export default function AnalisePerformanceJDD({ 
    auth,
    reference,
    currentAnalysis,
    currentMonth,
    currentYear,
    readonly = false,
    isHistorical = false,
    // Team data
    teamMembers = [],
    topPerformers = [],
    teamObjectives = { api: 0, rgpds: 0, member_count: 0, submitted_count: 0 },
    monthlyComparison = { api_variance: 0, rgpds_variance: 0 },
    selectedMember = null,
    selectedMemberPerformance = null,
    userRole,
    globalTopPerformers = null,
    isViewingAsSupervisor = false
}) {

    const handleMemberSelect = (memberId) => {
        // Smooth scroll to top, then Inertia navigate to avoid full reload
        try { window.scrollTo({ top: 0, left: 0, behavior: 'smooth' }); } catch (_) { try { window.scrollTo(0, 0); } catch (_) {} }
        router.get(
            route('performance.analysis-directors', { member: memberId, year: currentYear, month: currentMonth }),
            {},
            { preserveScroll: false, preserveState: true }
        );
    };

    const teamDirectors = React.useMemo(() => teamMembers.filter(m => m.role_name === 'TeamDirector'), [teamMembers]);
    const [directorSearch, setDirectorSearch] = React.useState('');
    const filteredTeamDirectors = React.useMemo(() => {
        if (!directorSearch) return teamDirectors;
        const q = (directorSearch || '').toLowerCase();
        return teamDirectors.filter(td => (td.name || '').toLowerCase().includes(q));
    }, [teamDirectors, directorSearch]);

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            <div className="flex justify-end">
                <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'consultants'} />
                <NavButton label="Diretores" path="performance.analysis-directors" active={reference === 'directors'} />
                <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
            </div>

            {/* No local tab buttons; tabs are in the header */}

            {reference === 'consultants' && (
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
                        console.log(scopedObjectives);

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
                        isViewingAsSupervisor={isViewingAsSupervisor}
                    />
                )
            )}

            {reference === 'directors' && (
                selectedMember ? (
                    (() => {
                        // Build director-scoped stats from teamMembers list
                        const directorId = selectedMember.role_name === 'TeamDirector' ? selectedMember.id : selectedMember.supervisor_id;
                        const directorConsultants = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === directorId);
                        const submitted = directorConsultants.filter(c => !!c.current_performance);
                        const scopedObjectives = {
                            api: submitted.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0),
                            rgpds: submitted.reduce((sum, c) => sum + (parseInt(c.current_performance?.rgpds) || 0), 0),
                            member_count: directorConsultants.length,
                            submitted_count: submitted.length,
                        };
                        
                        // TOP 3 DIRETORES DE EQUIPA - use global top performers (all team directors from platform)
                        const directorsWithPerformance = globalTopPerformers ? globalTopPerformers.map(performer => ({
                            id: performer.id,
                            api: parseFloat(performer.api) || 0,
                            user: { id: performer.user.id, name: performer.user.name }
                        })) : [];
                        
                        // Keep allDirectors for dropdown functionality
                        const allDirectors = teamMembers.filter(m => m.role_name === 'TeamDirector');
                        
                        const scopedMonthly = { api_variance: 0, rgpds_variance: 0 };
                        return (
                            <TeamList
                                teamMembers={teamMembers}
                                topPerformers={directorsWithPerformance}
                                teamObjectives={scopedObjectives}
                                monthlyComparison={scopedMonthly}
                                selectedMember={selectedMember}
                                selectedMemberPerformance={selectedMemberPerformance}
                                currentYear={currentYear}
                                currentMonth={currentMonth}
                                userRole={userRole}
                                showDirectorsDropdown={true}
                                allDirectors={allDirectors}
                                onDirectorSelect={handleMemberSelect}
                                isViewingAsSupervisor={isViewingAsSupervisor}
                            />
                        );
                    })()
                ) : (
                    <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none">
                        <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-center mb-6">
                            <div className="col-span-1 lg:col-span-6">
                                <h2 className="text-2xl font-bold text-gray-900">Seleciona o diretor de equipa que queres avaliar</h2>
                                <p className="text-gray-600">O API indicado é o total da equipa</p>
                            </div>
                            <div className="col-span-1 lg:col-span-6">
                                <input
                                    type="text"
                                    value={directorSearch}
                                    onChange={(e) => setDirectorSearch(e.target.value)}
                                    placeholder="Procurar diretor por nome..."
                                    className="w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                />
                            </div>
                        </div>
                        {filteredTeamDirectors.length === 0 ? (
                            <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                                Nenhum diretor encontrado.
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-6">
                                {filteredTeamDirectors.map(td => {
                                const consultants = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === td.id);
                                const submitted = consultants.filter(c => c.has_submitted);
                                
                                // Director's own API
                                const directorApi = parseFloat(td.current_performance?.api) || 0;
                                
                                // Consultants' API
                                const consultantsApi = submitted.reduce((sum, c) => sum + (parseFloat(c.api_goal) || 0), 0);
                                
                                // Team total (director + consultants)
                                const teamTotalApi = directorApi + consultantsApi;
                                
                                return (
                                    <TeamMemberCard
                                        key={td.id}
                                        member={td}
                                        onMemberSelect={() => handleMemberSelect(td.id)}
                                        clickable={true}
                                        highlightDirector={false}
                                        apiOverride={teamTotalApi}
                                    />
                                );
                                })}
                            </div>
                        )}
                    </div>
                )
            )}

            {reference === 'personal' && (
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


