import TeamMemberCard from "./TeamMemberCard";
import TeamMemberIndividualView from "./TeamMemberIndividualView";
import { useMemo, useState } from "react";
import { router } from "@inertiajs/react";
import { FaUsers } from 'react-icons/fa';
import { ChevronLeft, ChevronRight } from "lucide-react";

export default function TeamList({ 
    teamMembers, 
    topPerformers, 
    teamObjectives, 
    monthlyComparison,
    selectedMember,
    selectedMemberPerformance,
    currentYear,
    currentMonth,
    userRole,
    includeDirector = false,
    directorPerformance = null,
    directorUser = null,
    showDirectorsDropdown = false,
    allDirectors = [],
    onDirectorSelect = null,
    showConsultantsTop3 = false,
    showDistrictDirectorsTop3 = false,
    consultantDirector = null,
    allConsultants = [],
    isViewingAsSupervisor = false,
    auth = null,
    isConsultantsPage = false,
    reference = null
}) {
    const [viewMode, setViewMode] = useState(selectedMember ? 'individual' : 'list');
    const [selectedDirectorId, setSelectedDirectorId] = useState(null);
    const [directorIndex, setDirectorIndex] = useState(0);
    const [searchQuery, setSearchQuery] = useState('');

    // Build role-based collections (hooks must be before any early return)
    const teamDirectors = useMemo(() => teamMembers.filter(m => m.role_name === 'TeamDirector'), [teamMembers]);
    const consultants = useMemo(() => teamMembers.filter(m => m.role_name === 'Consultant'), [teamMembers]);

    const consultantsOfSelectedDirector = useMemo(() => {
        const dirId = selectedDirectorId ?? teamDirectors[directorIndex]?.id;
        if (!dirId) return [];
        return consultants.filter(c => c.supervisor_id === dirId);
    }, [consultants, selectedDirectorId, teamDirectors, directorIndex]);

    const currentDirector = useMemo(() => {
        if (selectedDirectorId) return teamDirectors.find(td => td.id === selectedDirectorId) || null;
        return teamDirectors[directorIndex] || null;
    }, [teamDirectors, selectedDirectorId, directorIndex]);

    const goPrevDirector = () => setDirectorIndex(idx => (idx - 1 + teamDirectors.length) % Math.max(teamDirectors.length, 1));
    const goNextDirector = () => setDirectorIndex(idx => (idx + 1) % Math.max(teamDirectors.length, 1));

    // Pagination logic for team directors carousel
    const totalPages = teamDirectors.length;
    const currentDirectorIndex = selectedDirectorId ? 
        teamDirectors.findIndex(td => td.id === selectedDirectorId) : 
        directorIndex;

    const normalize = (s) => (s || '').toString().toLowerCase();
    const filteredTeamMembers = useMemo(() => {
        if (!searchQuery) return teamMembers;
        const q = normalize(searchQuery);
        return teamMembers.filter(m => normalize(m.name).includes(q));
    }, [teamMembers, searchQuery]);

    const filteredConsultantsOfSelectedDirector = useMemo(() => {
        if (!searchQuery) return consultantsOfSelectedDirector;
        const q = normalize(searchQuery);
        return consultantsOfSelectedDirector.filter(c => normalize(c.name).includes(q));
    }, [consultantsOfSelectedDirector, searchQuery]);

    const handleMemberSelect = (memberId) => {
        // Scroll to top to emphasize navigation and open consultant details
        try { window.scrollTo({ top: 0, left: 0, behavior: 'smooth' }); } catch (_) { try { window.scrollTo(0, 0); } catch (_) {} }
        
        // Check if we're clicking on a TeamDirector in the consultants page as JuniorDistrictDirector
        const path = (typeof window !== 'undefined' && window.location && window.location.pathname) ? window.location.pathname : '';
        const isDirectors = path.includes('/analise-performance/diretores');
        const isConsultants = path.includes('/analise-performance/consultores');
        
        // If we're on consultants page and clicking on a TeamDirector as JuniorDistrictDirector,
        // find the first consultant of that director and navigate to them instead
        if (isConsultants && userRole === 'JuniorDistrictDirector') {
            const clickedMember = teamMembers.find(m => m.id === memberId);
            
            if (clickedMember && clickedMember.role_name === 'TeamDirector') {
                // Find the first consultant under this director
                const directorConsultants = consultants.filter(c => c.supervisor_id === memberId);
                
                if (directorConsultants.length > 0) {
                    // Navigate to the first consultant instead
                    router.get(route('performance.analysis-consultants', { member: directorConsultants[0].id, year: currentYear, month: currentMonth }), {}, { preserveScroll: false, preserveState: true });
                    return;
                }
            }
        }
        
        // Default behavior for all other cases
        const destination = isDirectors ? 'performance.analysis-directors' : 'performance.analysis-consultants';
        router.get(route(destination, { member: memberId, year: currentYear, month: currentMonth }), {}, { preserveScroll: false, preserveState: true });
    };

    const handleBackToList = () => {
        try {
            const path = window.location.pathname || '/';
            router.visit(path, { method: 'get', preserveScroll: true, preserveState: true, replace: true });
        } catch (_) {
            router.get(route('performance.analysis-consultants'), {}, { preserveScroll: true, preserveState: true });
        }
    };
    // If a member is selected, show individual view
    if (selectedMember) {
        return (
            <TeamMemberIndividualView
                selectedMember={selectedMember}
                performance={selectedMemberPerformance}
                topPerformers={topPerformers}
                teamObjectives={teamObjectives}
                monthlyComparison={monthlyComparison}
                teamMembers={teamMembers}
                currentYear={currentYear}
                currentMonth={currentMonth}
                readonly={true}
                onBackToList={handleBackToList}
                onMemberChange={handleMemberSelect}
                includeDirector={includeDirector}
                directorPerformance={directorPerformance}
                directorUser={directorUser}
                userRole={userRole}
                showDirectorsDropdown={showDirectorsDropdown}
                allDirectors={allDirectors}
                onDirectorSelect={onDirectorSelect}
                showConsultantsTop3={showConsultantsTop3}
                showDistrictDirectorsTop3={showDistrictDirectorsTop3}
                consultantDirector={consultantDirector}
                allConsultants={allConsultants}
                isViewingAsSupervisor={isViewingAsSupervisor}
                auth={auth}
                reference={reference}
            />
        );
    }

    if (teamMembers.length === 0) {
        return (
            <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none text-center">
                <div className="w-24 h-24 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-4">
                    <FaUsers className="w-12 h-12 text-gray-400" />
                </div>
                <h3 className="text-lg font-medium text-gray-900 mb-2">Nenhum membro da equipa</h3>
                <p className="text-gray-500">Não tens membros da equipa para avaliar.</p>
            </div>
        );
    }

    return (
        <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6">
            {/* Header */}
            <div className="mb-2">
                {userRole === 'JuniorDistrictDirector' ? (
                    selectedMember ? null : (
                        <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-center">
                            <div className="col-span-1 lg:col-span-6">
                                <h2 className="text-2xl font-bold text-gray-900">Seleciona o consultor que queres avaliar</h2>
                                <p className="text-gray-600">Clica nas setas para rolar entre equipas</p>
                            </div>
                            <div className="col-span-1 lg:col-span-6">
                                <input
                                    type="text"
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder="Procurar consultor por nome..."
                                    className="w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                />
                            </div>
                        </div>
                    )
                ) : (
                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-center">
                        <div className="col-span-1 lg:col-span-6">
                            <h2 className="text-2xl font-bold text-gray-900">Seleciona a pessoa que queres avaliar</h2>
                            <p className="text-gray-600">Clique numa pessoa para ver a sua análise de performance</p>
                        </div>
                        <div className="col-span-1 lg:col-span-6">
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder="Procurar consultor por nome..."
                                className="w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                            />
                        </div>
                    </div>
                )}
            </div>

            {/* Team Members Grid */}
            {userRole === 'JuniorDistrictDirector' ? (
                <div className="relative">
                    {/* Mobile layout (<lg): Vertical stack with arrows above */}
                    <div className="lg:hidden">
                        {/* Mobile arrows - only show if more than 1 team director */}
                        {teamDirectors.length > 1 && (
                            <div className="flex justify-center gap-4 mb-6">
                                <button 
                                    onClick={goPrevDirector} 
                                    className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                    aria-label="Equipa anterior"
                                >
                                    <ChevronLeft className="w-12 h-12" />
                                </button>
                                <button 
                                    onClick={goNextDirector} 
                                    className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                    aria-label="Próxima equipa"
                                >
                                    <ChevronRight className="w-12 h-12" />
                                </button>
                            </div>
                        )}
                        
                        {/* Director card - full width */}
                        {currentDirector && (() => {
                            // Calculate director's individual API
                            const directorApi = parseFloat(currentDirector.current_performance?.api) || 0;
                            
                            // Calculate consultants' API total
                            const consultantsApi = filteredConsultantsOfSelectedDirector.reduce((sum, c) => 
                                sum + (parseFloat(c.current_performance?.api) || 0), 0
                            );
                            
                            // Team total (director + consultants)
                            const teamTotalApi = directorApi + consultantsApi;
                            
                            return (
                                <div className="mb-6">
                                    <TeamMemberCard 
                                        member={currentDirector} 
                                        onMemberSelect={() => handleMemberSelect(currentDirector.id)} 
                                        clickable={showDirectorsDropdown}
                                        individualApi={directorApi}
                                        apiOverride={teamTotalApi}
                                        userRole={userRole}
                                        isConsultantsPage={isConsultantsPage}
                                    />
                                </div>
                            );
                        })()}
                        
                        {/* Consultants grid - responsive columns */}
                        {filteredConsultantsOfSelectedDirector.length === 0 ? (
                            <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                                Nenhum resultado para a pesquisa.
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-6">
                                {filteredConsultantsOfSelectedDirector.map(c => (
                                    <TeamMemberCard key={c.id} member={c} onMemberSelect={handleMemberSelect} userRole={userRole} />
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Desktop layout (>=lg): Horizontal carousel with arrows on edges */}
                    <div className="hidden lg:block">
                        {teamDirectors.length > 1 ? (
                            <div className="flex items-center gap-6">
                                {/* Left arrow - positioned on left edge */}
                                <button 
                                    onClick={goPrevDirector} 
                                    className="flex-shrink-0 p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                    aria-label="Equipa anterior"
                                >
                                    <ChevronLeft className="w-12 h-12" />
                                </button>
                                
                                {/* Cards container */}
                                <div className="flex-1 flex gap-6">
                                    {/* Director card */}
                                    {currentDirector && (() => {
                                        // Calculate director's individual API
                                        const directorApi = parseFloat(currentDirector.current_performance?.api) || 0;
                                        
                                        // Calculate consultants' API total
                                        const consultantsApi = filteredConsultantsOfSelectedDirector.reduce((sum, c) => 
                                            sum + (parseFloat(c.current_performance?.api) || 0), 0
                                        );
                                        
                                        // Team total (director + consultants)
                                        const teamTotalApi = directorApi + consultantsApi;
                                        
                                        return (
                                            <div className="flex-shrink-0 m-auto">
                                                <TeamMemberCard 
                                                    member={currentDirector} 
                                                    onMemberSelect={() => handleMemberSelect(currentDirector.id)} 
                                                    clickable={showDirectorsDropdown}
                                                    individualApi={directorApi}
                                                    apiOverride={teamTotalApi}
                                                    userRole={userRole}
                                                    isConsultantsPage={isConsultantsPage}
                                                />
                                            </div>
                                        );
                                    })()}
                                    
                                    {/* Consultants grid */}
                                    <div className="flex-1">
                                        {filteredConsultantsOfSelectedDirector.length === 0 ? (
                                            <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                                                Nenhum resultado para a pesquisa.
                                            </div>
                                        ) : (
                                            <div className="grid grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 gap-6">
                                                {filteredConsultantsOfSelectedDirector.map(c => (
                                                    <TeamMemberCard key={c.id} member={c} onMemberSelect={handleMemberSelect} userRole={userRole} />
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                </div>
                                
                                {/* Right arrow - positioned on right edge */}
                                <button 
                                    onClick={goNextDirector} 
                                    className="flex-shrink-0 p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                    aria-label="Próxima equipa"
                                >
                                    <ChevronRight className="w-12 h-12" />
                                </button>
                            </div>
                        ) : (
                            /* No arrows needed - show layout directly */
                            <div className="flex gap-6 items-center">
                                {/* Director card */}
                                {currentDirector && (() => {
                                    // Calculate director's individual API
                                    const directorApi = parseFloat(currentDirector.current_performance?.api) || 0;
                                    
                                    // Calculate consultants' API total
                                    const consultantsApi = filteredConsultantsOfSelectedDirector.reduce((sum, c) => 
                                        sum + (parseFloat(c.current_performance?.api) || 0), 0
                                    );
                                    
                                    // Team total (director + consultants)
                                    const teamTotalApi = directorApi + consultantsApi;
                                    
                                    return (
                                        <div className="flex-shrink-0">
                                            <TeamMemberCard 
                                                member={currentDirector} 
                                                onMemberSelect={() => handleMemberSelect(currentDirector.id)} 
                                                clickable={showDirectorsDropdown}
                                                individualApi={directorApi}
                                                apiOverride={teamTotalApi}
                                                userRole={userRole}
                                                isConsultantsPage={isConsultantsPage}
                                            />
                                        </div>
                                    );
                                })()}
                                
                                {/* Consultants grid */}
                                <div className="flex-1">
                                    {filteredConsultantsOfSelectedDirector.length === 0 ? (
                                        <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                                            Nenhum resultado para a pesquisa.
                                        </div>
                                    ) : (
                                        <div className="grid grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 gap-6">
                                            {filteredConsultantsOfSelectedDirector.map(c => (
                                                <TeamMemberCard key={c.id} member={c} onMemberSelect={handleMemberSelect} userRole={userRole} />
                                            ))}
                                        </div>
                                    )}
                                </div>
                            </div>
                        )}
                    </div>
                    
                    {/* Page indicator for team directors carousel */}
                    {totalPages > 1 && (
                        <div className="flex justify-center mt-6">
                            <div className="flex items-center gap-2">
                                <span className="text-sm text-gray-600">
                                    Equipa {currentDirectorIndex + 1} de {totalPages}
                                </span>
                                <div className="flex gap-1">
                                    {Array.from({ length: totalPages }, (_, i) => (
                                        <button
                                            key={i}
                                            onClick={() => setDirectorIndex(i)}
                                            className={`w-2 h-2 rounded-full transition-colors ${
                                                i === currentDirectorIndex ? 'bg-lf-blue' : 'bg-gray-300'
                                            }`}
                                            aria-label={`Ir para equipa ${i + 1}`}
                                        />
                                    ))}
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            ) : (
                filteredTeamMembers.length === 0 ? (
                    <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                        Nenhum resultado para a pesquisa.
                    </div>
                ) : (
                    <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-4">
                        {filteredTeamMembers.map((member) => (
                            <TeamMemberCard key={member.id} member={member} onMemberSelect={handleMemberSelect} userRole={userRole} />
                        ))}
                    </div>
                )
            )}
        </div>
    );
}
