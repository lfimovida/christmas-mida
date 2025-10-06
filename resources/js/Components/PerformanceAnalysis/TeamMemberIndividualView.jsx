import PerformanceAnalysis from "./Display";
import TopPerformersList from "./TopPerformersList";
import TeamObjectivesGauge from "./TeamObjectivesGauge";
import { useEffect, useMemo, useState } from "react";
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
    includeDirector = false,
    directorPerformance = null,
    directorUser = null,
    userRole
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

    // Local state for including director without URL/localStorage
    const [includeDirectorLocal, setIncludeDirectorLocal] = useState(!!includeDirector);

    // Compute a combined top performers list
    const effectiveTopPerformers = useMemo(() => {
        let base = topPerformers || [];

        // Case 1: TeamDirector self-view toggle (no URL/localStorage)
        if (userRole === 'TeamDirector' && includeDirectorLocal && directorPerformance && directorUser) {
            const directorEntry = {
                id: `director-${directorUser.id}`,
                user: { id: directorUser.id, name: directorUser.name },
                api: directorPerformance.api ?? 0,
                rgpds: directorPerformance.rgpds ?? 0,
            };
            const alreadyIn = base.some(tp => tp.user?.id === directorUser.id);
            base = alreadyIn ? base : [directorEntry, ...base];
        }

        // Case 2: JuniorDistrictDirector viewing a TeamDirector details — include that director
        if (userRole === 'JuniorDistrictDirector' && teamMember?.role_name === 'TeamDirector' && performance) {
            const directorEntry = {
                id: `director-${teamMember.id}`,
                user: { id: teamMember.id, name: teamMember.name },
                api: performance.api ?? 0,
                rgpds: performance.rgpds ?? 0,
            };
            const alreadyIn = base.some(tp => tp.user?.id === teamMember.id);
            base = alreadyIn ? base : [directorEntry, ...base];
        }

        // Case 3: JuniorDistrictDirector viewing a Consultant — include that consultant's director
        if (userRole === 'JuniorDistrictDirector' && teamMember?.role_name === 'Consultant') {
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
    }, [topPerformers, userRole, includeDirectorLocal, directorPerformance, directorUser, teamMember, performance]);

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
                                // Only show the selected director and their consultants
                                const currentIsDirector = teamMember?.role_name === 'TeamDirector';
                                const directorId = currentIsDirector ? teamMember.id : teamMember?.supervisor_id;
                                const directorOption = teamMembers.find(m => m.id === directorId);
                                const consultantOptions = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === directorId);
                                const options = [];
                                if (directorOption) options.push(directorOption);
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
                <div className="space-y-6 lg:col-span-5">
                    
                    {/* Top Performers */}
                    <div className="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                        <div className="flex items-center justify-between mb-4">
                            {userRole === 'TeamDirector' && (
                                <label className="inline-flex items-center space-x-2 text-sm text-gray-700">
                                    <input
                                        type="checkbox"
                                        className="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                                        checked={includeDirectorLocal}
                                        onChange={(e) => setIncludeDirectorLocal(e.target.checked)}
                                    />
                                    <span>Incluir o meu desempenho no TOP 3</span>
                                </label>
                            )}
                        </div>
                        <TopPerformersList topPerformers={effectiveTopPerformers} />
                    </div>

                    {/* Team Objectives */}
                    <div className="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                        <TeamObjectivesGauge 
                            teamObjectives={teamObjectives}
                            monthlyComparison={monthlyComparison}
                        />
                    </div>
                </div>
            </div>
        </div>
    );
}
