import TeamMemberCard from "./TeamMemberCard";
import TeamMemberIndividualView from "./TeamMemberIndividualView";
import { useMemo, useState } from "react";
import { router } from "@inertiajs/react";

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
    isViewingAsSupervisor = false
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
        // Navigate to the current tab base path with member param
        const path = (typeof window !== 'undefined' && window.location && window.location.pathname) ? window.location.pathname : '';
        const isDirectors = path.includes('/analise-performance/diretores');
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
                isViewingAsSupervisor={isViewingAsSupervisor}
            />
        );
    }

    if (teamMembers.length === 0) {
        return (
            <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none text-center">
                <div className="w-24 h-24 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-4">
                    <svg className="w-12 h-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197m13.5-9a2.5 2.5 0 11-5 0 2.5 2.5 0 015 0z" />
                    </svg>
                </div>
                <h3 className="text-lg font-medium text-gray-900 mb-2">Nenhum membro da equipa</h3>
                <p className="text-gray-500">Não tens membros da equipa para avaliar.</p>
            </div>
        );
    }

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6">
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
                <div className="grid grid-cols-1 lg:grid-cols-5 gap-6 items-start">
                    {/* Left: current director card with arrows */}
                    <div className="lg:col-span-1">
                        <div className="flex items-center justify-between mb-3">
                            <button onClick={goPrevDirector} className="p-2 text-lf-blue hover:lf-blue-hover">◀</button>
                            <button onClick={goNextDirector} className="p-2 text-lf-blue hover:lf-blue-hover">▶</button>
                        </div>
                        {currentDirector && (
                            <TeamMemberCard member={currentDirector} onMemberSelect={() => handleMemberSelect(currentDirector.id)} clickable={showDirectorsDropdown} />
                        )}
                    </div>
                    {/* Right: consultants grid */}
                    <div className="lg:col-span-4">
                        {filteredConsultantsOfSelectedDirector.length === 0 ? (
                            <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                                Nenhum resultado para a pesquisa.
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
                                {filteredConsultantsOfSelectedDirector.map(c => (
                                    <TeamMemberCard key={c.id} member={c} onMemberSelect={handleMemberSelect} />
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            ) : (
                filteredTeamMembers.length === 0 ? (
                    <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                        Nenhum resultado para a pesquisa.
                    </div>
                ) : (
                    <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-4">
                        {filteredTeamMembers.map((member) => (
                            <TeamMemberCard key={member.id} member={member} onMemberSelect={handleMemberSelect} />
                        ))}
                    </div>
                )
            )}
        </div>
    );
}
