import React from "react";
import { router } from "@inertiajs/react";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import TeamList from "@/Components/PerformanceAnalysis/TeamList";
import NavButton from "@/Components/Dashboard/NavButton";
import TeamMemberCard from "@/Components/PerformanceAnalysis/TeamMemberCard";
import AnalisePerformancePessoal from "@/Components/PerformanceAnalysis/Display";
import { ChevronLeft, ChevronRight } from "lucide-react";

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
    teamObjectives = { api: 0, rgpds: 0, recruitment: 0 },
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
    const [currentPage, setCurrentPage] = React.useState(0);
    
    const filteredTeamDirectors = React.useMemo(() => {
        if (!directorSearch) return teamDirectors;
        const q = (directorSearch || '').toLowerCase();
        return teamDirectors.filter(td => (td.name || '').toLowerCase().includes(q));
    }, [teamDirectors, directorSearch]);

    // Pagination logic based on screen size
    const getItemsPerPage = () => {
        if (typeof window === 'undefined') return 10; // Default for SSR
        
        const width = window.innerWidth;
        if (width >= 1280) return 10; // xl and up (5 columns)
        if (width >= 1024) return 6;  // lg to xl (3 columns)
        if (width >= 768) return 4;  // md to lg (2 columns)
        return 1; // sm and below (1 column)
    };

    const [itemsPerPage, setItemsPerPage] = React.useState(getItemsPerPage);
    
    // Update items per page on window resize
    React.useEffect(() => {
        const handleResize = () => {
            setItemsPerPage(getItemsPerPage());
        };
        
        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, []);

    const totalPages = Math.ceil(filteredTeamDirectors.length / itemsPerPage);
    const startIndex = currentPage * itemsPerPage;
    const endIndex = startIndex + itemsPerPage;
    const currentDirectors = filteredTeamDirectors.slice(startIndex, endIndex);

    const goToPrevPage = () => {
        setCurrentPage(prev => (prev - 1 + totalPages) % Math.max(totalPages, 1));
    };

    const goToNextPage = () => {
        setCurrentPage(prev => (prev + 1) % Math.max(totalPages, 1));
    };

    // Reset to first page when search changes
    React.useEffect(() => {
        setCurrentPage(0);
    }, [directorSearch]);

    // Render mobile navigation options for JuniorDistrictDirector
    const renderMobileOptions = () => {
        return [
            { value: 'directors', label: 'Diretores', path: '/analise-performance/diretores' },
            { value: 'consultants', label: 'Consultores', path: '/analise-performance/consultores' },
            { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
        ];
    };

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            {/* Desktop Navigation - xl and above */}
            <div className="hidden xl:flex justify-end">
                <NavButton label="Diretores" path="performance.analysis-directors" active={reference === 'directors'} />
                <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'consultants'} />
                <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
            </div>

            {/* Mobile Navigation - xl and below */}
            <div className="xl:hidden flex justify-end mb-4">
                <select 
                    value={reference} 
                    onChange={(e) => {
                        const selectedReference = e.target.value;
                        const options = renderMobileOptions();
                        const selectedOption = options.find(opt => opt.value === selectedReference);
                        if (selectedOption) {
                            router.visit(selectedOption.path);
                        }
                    }}
                    className="px-4 py-2 border border-gray-300 rounded-lg bg-white text-gray-700 focus:outline-none focus:ring-2 focus:ring-lf-blue focus:border-transparent min-w-[200px]"
                >
                    {renderMobileOptions().map(option => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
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
                                isConsultantsPage={reference === 'consultants'}
                                reference={reference}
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
                        showDirectorsDropdown={true}
                        isViewingAsSupervisor={isViewingAsSupervisor}
                        isConsultantsPage={reference === 'consultants'}
                        reference={reference}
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
                            api: submitted.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0) +
                                (parseFloat(selectedMember.current_performance?.api) || 0),
                            rgpds: submitted.reduce((sum, c) => sum + (parseInt(c.current_performance?.rgpds) || 0), 0) +
                                (parseInt(selectedMember.current_performance?.rgpds) || 0),
                            recruitment: directorConsultants.filter(c => {
                                if (!c.register_date) return false;
                                const registerDate = new Date(c.register_date);
                                return registerDate.getFullYear() === parseInt(currentYear) && 
                                       registerDate.getMonth() + 1 === parseInt(currentMonth);
                            }).length,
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
                                auth={auth}
                                isConsultantsPage={reference === 'consultants'}
                                reference={reference}
                            />
                        );
                    })()
                ) : (
                    <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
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
                            <div className="relative">
                                {/* Mobile layout (<md): Vertical stack with arrows above */}
                                <div className="md:hidden">
                                    {/* Mobile arrows - only show if more than itemsPerPage */}
                                    {filteredTeamDirectors.length > itemsPerPage && (
                                        <div className="flex justify-center gap-4 mb-6">
                                            <button 
                                                onClick={goToPrevPage} 
                                                className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                                aria-label="Página anterior"
                                                disabled={totalPages <= 1}
                                            >
                                                <ChevronLeft className="w-12 h-12" />
                                            </button>
                                            <button 
                                                onClick={goToNextPage} 
                                                className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                                aria-label="Próxima página"
                                                disabled={totalPages <= 1}
                                            >
                                                <ChevronRight className="w-12 h-12" />
                                            </button>
                                        </div>
                                    )}
                                    
                                    {/* Directors grid - single column on mobile */}
                                    <div className="grid grid-cols-1 gap-6">
                                        {currentDirectors.map(td => {
                                            const consultants = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === td.id);
                                            const submitted = consultants.filter(c => c.has_submitted);
                                            
                                            // Director's own API
                                            const directorApi = parseFloat(td.current_performance?.api) || 0;
                                            
                                            // Consultants' API
                                            const consultantsApi = submitted.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0);
                                            
                                            // Team total (director + consultants)
                                            const teamTotalApi = directorApi + consultantsApi;
                                            
                                            return (
                                                <TeamMemberCard
                                                    key={td.id}
                                                    member={td}
                                                    onMemberSelect={() => handleMemberSelect(td.id)}
                                                    clickable={true}
                                                    highlightDirector={true}
                                                    apiOverride={teamTotalApi}
                                                    individualApi={directorApi}
                                                    userRole={userRole}
                                                    isConsultantsPage={reference === 'consultants'}
                                                />
                                            );
                                        })}
                                    </div>
                                </div>

                                {/* Desktop layout (>=md): Horizontal carousel with arrows on edges */}
                                <div className="hidden md:block">
                                    {filteredTeamDirectors.length > itemsPerPage ? (
                                        <div className="flex items-center gap-6">
                                            {/* Left arrow - positioned on left edge */}
                                            <button 
                                                onClick={goToPrevPage} 
                                                className="flex-shrink-0 p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                                aria-label="Página anterior"
                                                disabled={totalPages <= 1}
                                            >
                                                <ChevronLeft className="w-12 h-12" />
                                            </button>
                                            
                                            {/* Directors grid container */}
                                            <div className="flex-1">
                                                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6">
                                                    {currentDirectors.map(td => {
                                                        const consultants = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === td.id);
                                                        const submitted = consultants.filter(c => c.has_submitted);
                                                        
                                                        // Director's own API
                                                        const directorApi = parseFloat(td.current_performance?.api) || 0;
                                                        
                                                        // Consultants' API
                                                        const consultantsApi = submitted.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0);
                                                        
                                                        // Team total (director + consultants)
                                                        const teamTotalApi = directorApi + consultantsApi;
                                                        
                                                        return (
                                                            <TeamMemberCard
                                                                key={td.id}
                                                                member={td}
                                                                onMemberSelect={() => handleMemberSelect(td.id)}
                                                                clickable={true}
                                                                highlightDirector={true}
                                                                apiOverride={teamTotalApi}
                                                                individualApi={directorApi}
                                                                userRole={userRole}
                                                                isConsultantsPage={reference === 'consultants'}
                                                            />
                                                        );
                                                    })}
                                                </div>
                                            </div>
                                            
                                            {/* Right arrow - positioned on right edge */}
                                            <button 
                                                onClick={goToNextPage} 
                                                className="flex-shrink-0 p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                                aria-label="Próxima página"
                                                disabled={totalPages <= 1}
                                            >
                                                <ChevronRight className="w-12 h-12" />
                                            </button>
                                        </div>
                                    ) : (
                                        /* No arrows needed - show grid directly */
                                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6">
                                            {currentDirectors.map(td => {
                                                const consultants = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === td.id);
                                                const submitted = consultants.filter(c => c.has_submitted);
                                                
                                                // Director's own API
                                                const directorApi = parseFloat(td.current_performance?.api) || 0;
                                                
                                                // Consultants' API
                                                const consultantsApi = submitted.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0);
                                                
                                                // Team total (director + consultants)
                                                const teamTotalApi = directorApi + consultantsApi;
                                                
                                                return (
                                                    <TeamMemberCard
                                                        key={td.id}
                                                        member={td}
                                                        onMemberSelect={() => handleMemberSelect(td.id)}
                                                        clickable={true}
                                                        highlightDirector={true}
                                                        apiOverride={teamTotalApi}
                                                        individualApi={directorApi}
                                                        userRole={userRole}
                                                        isConsultantsPage={reference === 'consultants'}
                                                    />
                                                );
                                            })}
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
                )
            )}

            {reference === 'personal' && (
                <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
                    <AnalisePerformancePessoal 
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