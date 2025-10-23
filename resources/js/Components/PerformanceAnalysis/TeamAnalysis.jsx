// Focus on the team analysis
import React from "react";
import { router } from "@inertiajs/react";
import TeamCard from "./TeamCard";
import TeamMemberIndividualView from "./TeamMemberIndividualView";
import { ChevronLeft, ChevronRight, ArrowLeft } from "lucide-react";

export default function TeamAnalysis({
    // Team data
    teamMembers = [],
    selectedMember = null,
    selectedMemberPerformance = null,
    userRole,
    globalTopPerformers = null,
    isViewingAsSupervisor = false,
    // Role-specific data
    districtDirectors = [],
    directors = [],
    consultants = [],
    coordinators = [],
    operationsDirector = [],
    currentYear,
    currentMonth,
    auth,
    reference
}) {
    // State for hierarchical navigation
    const [currentPhase, setCurrentPhase] = React.useState(1);
    const [selectedSupervisor, setSelectedSupervisor] = React.useState(null);
    const [navigationHistory, setNavigationHistory] = React.useState([]);

    // State for individual member view
    const [viewingMember, setViewingMember] = React.useState(null);

    // Check if there's a memberId in URL and set viewing member accordingly
    React.useEffect(() => {
        if (selectedMember) {
            setViewingMember(selectedMember);
        } else {
            setViewingMember(null);
        }
    }, [selectedMember]);

    // Get direct subordinates based on user role
    const getDirectSubordinates = () => {
        switch (userRole) {
            case 'CEO':
                return operationsDirector;
            case 'OperationsDirector':
                return coordinators;
            case 'Coordinator':
                return districtDirectors;
            case 'JuniorDistrictDirector':
                return directors;
            case 'TeamDirector':
                return consultants;
            case 'Consultant':
                return []; // Consultants have no subordinates
            default:
                return [];
        }
    };

    // Get subordinates of a specific member
    const getSubordinatesOf = (memberId) => {
        return teamMembers.filter(member => member.supervisor_id === memberId);
    };

    // Handle back to team list
    const handleBackToList = () => {
        // Navigate back to clean URL without any query parameters
        router.get(
            route('performance.analysis'),
            {},
            { preserveScroll: false, preserveState: true }
        );
    };

    // Handle viewing personal analysis
    const handleViewPersonalAnalysis = (memberId) => {
        // Navigate to URL with member parameter - use team route to maintain context
        router.get(
            route('performance.analysis.team', { member: memberId, year: currentYear, month: currentMonth }),
            {},
            { preserveScroll: false, preserveState: true }
        );
    };

    // Handle viewing team (navigate to next phase)
    const handleViewTeam = (memberId) => {
        const member = teamMembers.find(m => m.id === memberId);
        if (member) {
            // Add to navigation history
            setNavigationHistory(prev => [...prev, { phase: currentPhase, supervisor: selectedSupervisor }]);

            // Set new supervisor and increment phase
            setSelectedSupervisor(member);
            setCurrentPhase(prev => prev + 1);
        }
    };

    // Handle back navigation
    const handleBackNavigation = () => {
        if (navigationHistory.length > 0) {
            const lastState = navigationHistory[navigationHistory.length - 1];
            setNavigationHistory(prev => prev.slice(0, -1));
            setSelectedSupervisor(lastState.supervisor);
            setCurrentPhase(lastState.phase);
        } else {
            // Go back to phase 1
            setSelectedSupervisor(null);
            setCurrentPhase(1);
        }
    };

    // Get current team members to display
    const getCurrentTeamMembers = () => {
        if (selectedSupervisor) {
            return getSubordinatesOf(selectedSupervisor.id);
        }
        return getDirectSubordinates();
    };

    // Check if member has subordinates
    const hasSubordinates = (memberId) => {
        return getSubordinatesOf(memberId).length > 0;
    };

    // Pagination logic for team cards
    const getItemsPerPage = () => {
        if (typeof window === 'undefined') return 6; // Default for SSR

        const width = window.innerWidth;
        if (width >= 1280) return 6; // xl and up (3 columns)
        if (width >= 1024) return 4;  // lg to xl (2 columns)
        if (width >= 768) return 2;  // md to lg (2 columns)
        return 1; // sm and below (1 column)
    };

    const [itemsPerPage, setItemsPerPage] = React.useState(getItemsPerPage);
    const [currentPage, setCurrentPage] = React.useState(0);

    // Update items per page on window resize
    React.useEffect(() => {
        const handleResize = () => {
            setItemsPerPage(getItemsPerPage());
        };

        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, []);

    // Get current team members and paginate them
    const currentTeamMembers = getCurrentTeamMembers();
    const totalPages = Math.ceil(currentTeamMembers.length / itemsPerPage);
    const startIndex = currentPage * itemsPerPage;
    const endIndex = startIndex + itemsPerPage;
    const paginatedMembers = currentTeamMembers.slice(startIndex, endIndex);

    // Pagination handlers
    const goToPrevPage = () => {
        setCurrentPage(prev => (prev - 1 + totalPages) % Math.max(totalPages, 1));
    };

    const goToNextPage = () => {
        setCurrentPage(prev => (prev + 1) % Math.max(totalPages, 1));
    };

    // Reset pagination when team changes
    React.useEffect(() => {
        setCurrentPage(0);
    }, [selectedSupervisor, currentPhase]);

    // Get phase title based on current phase and user role
    const getPhaseTitle = () => {
        if (selectedSupervisor) {
            const roleName = selectedSupervisor.role_name;
            switch (roleName) {
                case 'OperationsDirector':
                    return 'Coordenadores';
                case 'Coordinator':
                    return 'Diretores de Distrito';
                case 'JuniorDistrictDirector':
                    return 'Diretores de Equipa';
                case 'TeamDirector':
                    return 'Consultores';
                default:
                    return 'Equipa';
            }
        }

        // Phase 1 titles based on user role
        switch (userRole) {
            case 'CEO':
                return 'Diretores de Operações';
            case 'OperationsDirector':
                return 'Coordenadores';
            case 'Coordinator':
                return 'Diretores de Distrito';
            case 'JuniorDistrictDirector':
                return 'Diretores de Equipa';
            case 'TeamDirector':
                return 'Consultores';
            default:
                return 'Equipa';
        }
    };

    // Get phase description
    const getPhaseDescription = () => {
        if (selectedSupervisor) {
            return `Equipa sob responsabilidade de ${selectedSupervisor.name}`;
        }
        return 'Seleciona um membro da equipa para ver a análise pessoal ou explorar a equipa';
    };

    return (
        <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
            {viewingMember ? (
                <TeamMemberIndividualView
                    selectedMember={viewingMember}
                    performance={viewingMember.current_performance}
                    topPerformers={globalTopPerformers || []}
                    teamObjectives={{
                        credits: parseFloat(viewingMember.credits_goal) || 0,
                        api: parseFloat(viewingMember.api_goal) || 0,
                        recruitment: parseInt(viewingMember.recruitment_goal) || 0
                    }}
                    currentYear={currentYear}
                    currentMonth={currentMonth}
                    readonly={true}
                    teamMembers={teamMembers}
                    onBackToList={handleBackToList}
                    userRole={userRole}
                    auth={auth}
                    reference={reference}
                />
            ) : (
                <div>
                    {/* Navigation Header */}
                    <div className="flex items-center justify-between mb-6">
                        <div>
                            <div className="flex items-center gap-3 mb-2">
                                {currentPhase > 1 && (
                                    <button
                                        onClick={handleBackNavigation}
                                        className="flex items-center gap-2 text-lf-blue hover:text-lf-blue-hover transition-colors"
                                    >
                                        <ArrowLeft className="w-5 h-5" />
                                        <span className="font-medium">Voltar</span>
                                    </button>
                                )}
                            </div>
                            <h2 className="text-2xl font-bold text-gray-900">{getPhaseTitle()}</h2>
                            <p className="text-gray-600">{getPhaseDescription()}</p>
                        </div>
                    </div>

                    {/* Team Cards */}
                    {currentTeamMembers.length === 0 ? (
                        <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                            Nenhum membro da equipa encontrado.
                        </div>
                    ) : (
                        <div className="relative">
                            {/* Mobile layout */}
                            <div className="md:hidden">
                                {currentTeamMembers.length > itemsPerPage && (
                                    <div className="flex justify-center gap-4 mb-6">
                                        <button
                                            onClick={goToPrevPage}
                                            className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                            aria-label="Página anterior"
                                            disabled={totalPages <= 1}
                                        >
                                            <ChevronLeft className="w-8 h-8" />
                                        </button>
                                        <button
                                            onClick={goToNextPage}
                                            className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                            aria-label="Próxima página"
                                            disabled={totalPages <= 1}
                                        >
                                            <ChevronRight className="w-8 h-8" />
                                        </button>
                                    </div>
                                )}

                                <div className="grid grid-cols-1 gap-6">
                                    {paginatedMembers.map(member => (
                                        <TeamCard
                                            key={member.id}
                                            member={member}
                                            onViewPersonalAnalysis={handleViewPersonalAnalysis}
                                            onViewTeam={handleViewTeam}
                                            hasSubordinates={hasSubordinates(member.id)}
                                            userRole={userRole}
                                        />
                                    ))}
                                </div>
                            </div>

                            {/* Desktop layout */}
                            <div className="hidden md:block">
                                {currentTeamMembers.length > itemsPerPage ? (
                                    <div className="flex items-center gap-6">
                                        <button
                                            onClick={goToPrevPage}
                                            className="flex-shrink-0 p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                            aria-label="Página anterior"
                                            disabled={totalPages <= 1}
                                        >
                                            <ChevronLeft className="w-8 h-8" />
                                        </button>

                                        <div className="flex-1">
                                            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                                                {paginatedMembers.map(member => (
                                                    <TeamCard
                                                        key={member.id}
                                                        member={member}
                                                        onViewPersonalAnalysis={handleViewPersonalAnalysis}
                                                        onViewTeam={handleViewTeam}
                                                        hasSubordinates={hasSubordinates(member.id)}
                                                        userRole={userRole}
                                                    />
                                                ))}
                                            </div>
                                        </div>

                                        <button
                                            onClick={goToNextPage}
                                            className="flex-shrink-0 p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                            aria-label="Próxima página"
                                            disabled={totalPages <= 1}
                                        >
                                            <ChevronRight className="w-8 h-8" />
                                        </button>
                                    </div>
                                ) : (
                                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                                        {paginatedMembers.map(member => (
                                            <TeamCard
                                                key={member.id}
                                                member={member}
                                                onViewPersonalAnalysis={handleViewPersonalAnalysis}
                                                onViewTeam={handleViewTeam}
                                                hasSubordinates={hasSubordinates(member.id)}
                                                userRole={userRole}
                                            />
                                        ))}
                                    </div>
                                )}
                            </div>

                            {/* Page indicator */}
                            {totalPages > 1 && (
                                <div className="flex justify-center mt-6">
                                    <div className="flex items-center gap-2">
                                        <span className="text-sm text-gray-600">
                                            Página {currentPage + 1} de {totalPages}
                                        </span>
                                        <div className="flex gap-1">
                                            {Array.from({ length: totalPages }, (_, i) => (
                                                <button
                                                    key={i}
                                                    onClick={() => setCurrentPage(i)}
                                                    className={`w-2 h-2 rounded-full transition-colors ${
                                                        i === currentPage ? 'bg-lf-blue' : 'bg-gray-300'
                                                    }`}
                                                    aria-label={`Ir para página ${i + 1}`}
                                                />
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
