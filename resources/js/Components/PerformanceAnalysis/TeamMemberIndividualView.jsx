import PerformanceAnalysis from "./Display";
import TopPerformersList from "./TopPerformersList";
import TotalObjectivesCircular from "./TotalObjectivesCircular";
import PerformanceDatePicker from "./DatePicker";
import { useMemo } from "react";
import { router } from "@inertiajs/react";

export default function TeamMemberIndividualView({ 
    selectedMember, 
    performance, 
    topPerformers, 
    teamObjectives, 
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
    showConsultantsTop3 = false,
    showDistrictDirectorsTop3 = false,
    consultantDirector = null,
    allConsultants = [],
    isViewingAsSupervisor = false,
    auth = null,
    reference = null
}) {

    // Removed persistence of includeDirector and URL manipulation

    const handleMemberChangeLocal = (memberId) => {
        try {
            const path = window.location.pathname || '/';
            router.visit(`${path}?member=${memberId}&year=${currentYear}&month=${currentMonth}`, { method: 'get', preserveScroll: true, preserveState: true, replace: true });
        } catch (_) {
            if (onMemberChange) onMemberChange(memberId);
        }
    };

    const handleDateChange = (year, month) => {
        try {
            const path = window.location.pathname || '/';
            router.visit(`${path}?member=${selectedMember.id}&year=${year}&month=${month}`, { 
                method: 'get', 
                preserveScroll: true, 
                preserveState: true, 
                replace: true 
            });
        } catch (_) {
            // Fallback if router fails
            window.location.href = `${window.location.pathname}?member=${selectedMember.id}&year=${year}&month=${month}`;
        }
    };

    // Compute a combined top performers list
    const effectiveTopPerformers = useMemo(() => {
        let base = topPerformers || [];

        // Case 1: JuniorDistrictDirector viewing a TeamDirector details — include that director
        // BUT NOT when showing directors dropdown (topPerformers already contains team totals)
        if (userRole === 'JuniorDistrictDirector' && selectedMember?.role_name === 'TeamDirector' && performance && !showDirectorsDropdown) {
            const directorEntry = {
                id: `director-${selectedMember.id}`,
                user: { id: selectedMember.id, name: selectedMember.name },
                api: performance.api ?? 0,
                rgpds: performance.rgpds ?? 0,
            };
            const alreadyIn = base.some(tp => tp.user?.id === selectedMember.id);
            base = alreadyIn ? base : [directorEntry, ...base];
        }

        // Case 2: JuniorDistrictDirector viewing a Consultant — include that consultant's director
        // BUT NOT when showing consultants top 3 (showConsultantsTop3 is true)
        if (userRole === 'JuniorDistrictDirector' && selectedMember?.role_name === 'Consultant' && !showConsultantsTop3) {
            console.log('Case 2');
            const directorId = selectedMember.supervisor_id;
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
    }, [topPerformers, userRole, selectedMember, performance, showDirectorsDropdown]);

    return (
        <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-12">
                
                {/* Left Side - Individual Performance */}
                <div className="space-y-6 lg:col-span-7">
                    
                    {/* Back Button, Date Picker and Member Dropdown */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
                        {/* Back Button */}
                        <div className="lg:col-span-1">
                            <button 
                                onClick={onBackToList}
                                className="w-full lg:w-auto inline-flex items-center justify-center px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500"
                            >
                                <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                                </svg>
                                Voltar à lista
                            </button>
                        </div>

                        {/* Member Dropdown and Date Picker */}
                        <div className="lg:col-span-1 space-y-4">
                            {/* Member Dropdown */}
                            <div>
                                {(() => {
                                    if (showDirectorsDropdown && allDirectors.length > 0) {
                                        // Show all directors dropdown
                                        return (
                                            <select
                                                value={selectedMember.id}
                                                onChange={(e) => onDirectorSelect ? onDirectorSelect(e.target.value) : handleMemberChangeLocal(e.target.value)}
                                                className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-lf-blue bg-white text-gray-700"
                                            >
                                                {allDirectors.map((director) => (
                                                    <option key={director.id} value={director.id}>
                                                        👤 {director.role_name === 'JuniorDistrictDirector' ? 'Diretor de Distrito: ' : 
                                                             director.role_name === 'Coordinator' ? 'Coordenador: ' :
                                                             director.role_name === 'OperationsDirector' ? 'Diretor de Operações: ' :
                                                             'Diretor: '}{director.name}
                                                    </option>
                                                ))}
                                            </select>
                                        );
                                    } else {
                                        // Check if this is a management user viewing consultants page
                                        const isManagementUser = ['Coordinator', 'OperationsDirector', 'CEO'].includes(userRole);
                                        const isConsultantsPage = showConsultantsTop3;
                                        
                                        if (isManagementUser && isConsultantsPage && allConsultants.length > 0) {
                                            // Show all consultants for management users on consultants page
                                            return (
                                                <select
                                                    value={selectedMember.id}
                                                    onChange={(e) => handleMemberChangeLocal(e.target.value)}
                                                    className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-lf-blue bg-white text-gray-700"
                                                >
                                                    {allConsultants.map((consultant) => (
                                                        <option key={consultant.id} value={consultant.id}>
                                                            👥 Consultor: {consultant.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            );
                                        } else {
                                            // Original behavior - show selected director and their consultants
                                            const currentIsDirector = selectedMember?.role_name === 'TeamDirector';
                                            const directorId = currentIsDirector ? selectedMember.id : selectedMember?.supervisor_id;
                                            const directorOption = teamMembers.find(m => m.id === directorId);
                                            const consultantOptions = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === directorId);
                                            const options = [];
                                            // Only add director to dropdown if we're on the directors page (showDirectorsDropdown is true)
                                            if (directorOption && showDirectorsDropdown) options.push(directorOption);
                                            options.push(...consultantOptions);
                                            return (
                                                <select
                                                    value={selectedMember.id}
                                                    onChange={(e) => handleMemberChangeLocal(e.target.value)}
                                                    className="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:outline-none focus:ring-2 focus:ring-lf-blue bg-white text-gray-700"
                                                >
                                                    {options.map((member) => (
                                                        <option key={member.id} value={member.id}>
                                                            {(member.role_name === 'TeamDirector' ? '👤 Diretor: ' : '👥 Consultor: ') + member.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            );
                                        }
                                    }
                                })()}
                            </div>

                            {/* Date Picker */}
                            <div>
                                <PerformanceDatePicker
                                    currentYear={currentYear}
                                    currentMonth={currentMonth}
                                    onDateChange={handleDateChange}
                                />
                            </div>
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
                        isViewingAsSupervisor={isViewingAsSupervisor}
                        isTeamMemberView={true}
                        selectedMember={selectedMember}
                        teamMembers={teamMembers}
                        auth={auth}
                        userRole={userRole}
                    />
                </div>

                {/* Right Side - Team Stats */}
                <div className="space-y-10 lg:col-span-5">
                    
                    {/* Top Performers */}
                    <TopPerformersList 
                        topPerformers={effectiveTopPerformers} 
                        title={
                            reference === 'coordinators' ? "TOP 3 COORDENADORES" :
                            reference === 'operations-director' ? "TOP 3 DIRETORES DE OPERAÇÕES" :
                            showDistrictDirectorsTop3 ? "TOP 3 DIRETORES DE DISTRITO" : 
                            showDirectorsDropdown ? "TOP 3 DIRETORES DE EQUIPA" : 
                            showConsultantsTop3 ? "TOP 3 CONSULTORES" : 
                            "TOP 3"
                        }
                        subtitle="COM O RESPETIVO API"
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                        reference={reference}
                    />
                    {/* Total Objectives Circular */}
                    <TotalObjectivesCircular 
                        teamObjectives={teamObjectives} 
                        showRecruitment={reference === 'directors'}
                        context={
                            reference === 'coordinators' ? "coordinators" :
                            reference === 'operations-director' ? "operations-director" :
                            showDirectorsDropdown ? "directors" : 
                            showConsultantsTop3 ? "consultants" : 
                            "team"
                        }
                        consultantDirector={consultantDirector}
                        reference={reference}
                    />
                </div>
            </div>
        </div>
    );
}
