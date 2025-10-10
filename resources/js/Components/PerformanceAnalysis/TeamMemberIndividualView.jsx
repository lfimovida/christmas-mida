import PerformanceAnalysis from "./Display";
import TopPerformersList from "./TopPerformersList";
import TotalObjectivesCircular from "./TotalObjectivesCircular";
import { useMemo } from "react";
import { router } from "@inertiajs/react";

export default function TeamMemberIndividualView({ 
    teamMember, 
    performance, 
    topPerformers, 
    teamObjectives, 
    monthlyComparison, 
    currentYear, 
    currentMonth,
    readonly = true,
    teamMembers = [],
    onBackToList,
    onMemberChange,
    userRole,
    showDirectorsDropdown = false,
    allDirectors = [],
    onDirectorSelect = null,
    showConsultantsTop3 = false
}) {

    const getInitials = (name) => {
        return name.split(' ').map(word => word[0]).join('').toUpperCase().slice(0, 2);
    };

    // Removed persistence of includeDirector and URL manipulation

    const handleMemberChangeLocal = (memberId) => {
        try {
            const path = window.location.pathname || '/';
            router.visit(`${path}?member=${memberId}`, { method: 'get', preserveScroll: true, preserveState: true, replace: true });
        } catch (_) {
            if (onMemberChange) onMemberChange(memberId);
        }
    };

    // Compute a combined top performers list
    const effectiveTopPerformers = useMemo(() => {
        let base = topPerformers || [];

        // Case 1: JuniorDistrictDirector viewing a TeamDirector details — include that director
        // BUT NOT when showing directors dropdown (topPerformers already contains team totals)
        if (userRole === 'JuniorDistrictDirector' && teamMember?.role_name === 'TeamDirector' && performance && !showDirectorsDropdown) {
            const directorEntry = {
                id: `director-${teamMember.id}`,
                user: { id: teamMember.id, name: teamMember.name },
                api: performance.api ?? 0,
                rgpds: performance.rgpds ?? 0,
            };
            const alreadyIn = base.some(tp => tp.user?.id === teamMember.id);
            base = alreadyIn ? base : [directorEntry, ...base];
        }

        // Case 2: JuniorDistrictDirector viewing a Consultant — include that consultant's director
        // BUT NOT when showing consultants top 3 (showConsultantsTop3 is true)
        if (userRole === 'JuniorDistrictDirector' && teamMember?.role_name === 'Consultant' && !showConsultantsTop3) {
            console.log('Case 2');
            const directorId = teamMember.supervisor_id;
            const director = teamMembers.find(m => m.id === directorId && m.role_name === 'TeamDirector');
            const directorPerf = director?.current_performance;
            if (director && directorPerf) {
                const directorEntry = {
                    id: `director-${director.id}`,
                    user: { id: director.id, name: director.name },
                    api: parseFloat(directorPerf.api ?? 0) || 0,
                    rgpds: directorPerf.rgpds ?? 0,
                };
                const alreadyIn = base.some(tp => tp.user?.id === director.id);
                base = alreadyIn ? base : [directorEntry, ...base];
            }
        }

        return base
            .slice()
            .sort((a, b) => (parseFloat(b.api || 0) - parseFloat(a.api || 0)))
            .slice(0, 3);
    }, [topPerformers, userRole, teamMember, performance, showDirectorsDropdown]);

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-8">
                
                {/* Left Side - Individual Performance */}
                <div className="space-y-6 lg:col-span-7">
                    
                    {/* Back Button & Navigation */}
                    <div className="flex flex-col sm:flex-row items-start sm:items-center justify-start sm:justify-between mb-6 gap-y-2 sm:gap-y-0">
                        <button 
                            onClick={onBackToList}
                            className="inline-flex items-center px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500"
                        >
                            <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                            </svg>
                            Voltar à lista
                        </button>

                        {/* Member Dropdown */}
                        <div className="flex items-center space-x-4">
                            {(() => {
                                if (showDirectorsDropdown && allDirectors.length > 0) {
                                    // Show all directors dropdown
                                    return (
                                        <select
                                            value={teamMember.id}
                                            onChange={(e) => onDirectorSelect ? onDirectorSelect(e.target.value) : handleMemberChangeLocal(e.target.value)}
                                            className="border-gray-300 rounded-md shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50"
                                        >
                                            {allDirectors.map((director) => (
                                                <option key={director.id} value={director.id}>
                                                    👤 Diretor: {director.name}
                                                </option>
                                            ))}
                                        </select>
                                    );
                                } else {
                                    // Original behavior - show selected director and their consultants
                                    const currentIsDirector = teamMember?.role_name === 'TeamDirector';
                                    const directorId = currentIsDirector ? teamMember.id : teamMember?.supervisor_id;
                                    const directorOption = teamMembers.find(m => m.id === directorId);
                                    const consultantOptions = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === directorId);
                                    const options = [];
                                    // Only add director to dropdown if we're on the directors page (showDirectorsDropdown is true)
                                    if (directorOption && showDirectorsDropdown) options.push(directorOption);
                                    options.push(...consultantOptions);
                                    return (
                                        <select
                                            value={teamMember.id}
                                            onChange={(e) => handleMemberChangeLocal(e.target.value)}
                                            className="border-gray-300 rounded-md shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50"
                                        >
                                            {options.map((member) => (
                                                <option key={member.id} value={member.id}>
                                                    {(member.role_name === 'TeamDirector' ? '👤 Diretor: ' : '👥 Consultor: ') + member.name}
                                                </option>
                                            ))}
                                        </select>
                                    );
                                }
                            })()}
                        </div>
                    </div>

                    {/* Performance Analysis Form */}
                    <PerformanceAnalysis
                        team={false}
                        currentAnalysis={performance}
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                        readonly={readonly}
                        isHistorical={false}
                        teamMember={teamMember}
                    />
                </div>

                {/* Right Side - Team Stats */}
                <div className="space-y-10 lg:col-span-5 px-6">
                    
                    {/* Top Performers */}
                    <TopPerformersList 
                        topPerformers={effectiveTopPerformers} 
                        title={showDirectorsDropdown ? "TOP 3 DIRETORES DE EQUIPA" : showConsultantsTop3 ? "TOP 3 CONSULTORES" : "TOP 3"}
                        subtitle="COM O RESPETIVO API"
                    />
                    
                    {/* Total Objectives Circular */}
                    <TotalObjectivesCircular teamObjectives={teamObjectives} />
                </div>
            </div>
        </div>
    );
}
