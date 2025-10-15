// Management page for performance analysis - accessible by Coordinator, OperationsDirector, and CEO roles
// Allows viewing and analyzing performance data for all organization members (District Directors, Team Directors, Consultants)
import React from "react";
import { router } from "@inertiajs/react";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import TeamList from "@/Components/PerformanceAnalysis/TeamList";
import NavButton from "@/Components/Dashboard/NavButton";
import TeamMemberCard from "@/Components/PerformanceAnalysis/TeamMemberCard";
import AnalisePerformancePessoal from "@/Components/PerformanceAnalysis/Display";
import { ChevronLeft, ChevronRight } from "lucide-react";

export default function ManagementPage({ 
    auth,
    reference,
    currentAnalysis,
    currentMonth,
    currentYear,
    readonly = false,
    isHistorical = false,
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
    consultants = []
}) {

    const handleMemberSelect = (memberId, tabType) => {
        // Smooth scroll to top, then Inertia navigate to avoid full reload
        try { window.scrollTo({ top: 0, left: 0, behavior: 'smooth' }); } catch (_) { try { window.scrollTo(0, 0); } catch (_) {} }
        
        let routeName;
        switch (tabType) {
            case 'district-directors':
                routeName = 'performance.analysis-district-directors';
                break;
            case 'directors':
                routeName = 'performance.analysis-directors';
                break;
            case 'consultants':
                routeName = 'performance.analysis-consultants';
                break;
            default:
                routeName = 'performance.analysis-district-directors';
        }
        
        router.get(
            route(routeName, { member: memberId, year: currentYear, month: currentMonth }),
            {},
            { preserveScroll: false, preserveState: true }
        );
    };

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

    // Pagination state for each tab
    const [districtDirectorSearch, setDistrictDirectorSearch] = React.useState('');
    const [districtDirectorPage, setDistrictDirectorPage] = React.useState(0);
    
    const [directorSearch, setDirectorSearch] = React.useState('');
    const [directorPage, setDirectorPage] = React.useState(0);
    
    const [consultantSearch, setConsultantSearch] = React.useState('');
    const [consultantPage, setConsultantPage] = React.useState(0);

    // Filtered lists
    const filteredDistrictDirectors = React.useMemo(() => {
        if (!districtDirectorSearch) return districtDirectors;
        const q = (districtDirectorSearch || '').toLowerCase();
        return districtDirectors.filter(dd => (dd.name || '').toLowerCase().includes(q));
    }, [districtDirectors, districtDirectorSearch]);

    const filteredDirectors = React.useMemo(() => {
        if (!directorSearch) return directors;
        const q = (directorSearch || '').toLowerCase();
        return directors.filter(d => (d.name || '').toLowerCase().includes(q));
    }, [directors, directorSearch]);

    const filteredConsultants = React.useMemo(() => {
        if (!consultantSearch) return consultants;
        const q = (consultantSearch || '').toLowerCase();
        return consultants.filter(c => (c.name || '').toLowerCase().includes(q));
    }, [consultants, consultantSearch]);

    // Pagination calculations
    const districtDirectorTotalPages = Math.ceil(filteredDistrictDirectors.length / itemsPerPage);
    const districtDirectorStartIndex = districtDirectorPage * itemsPerPage;
    const districtDirectorEndIndex = districtDirectorStartIndex + itemsPerPage;
    const currentDistrictDirectors = filteredDistrictDirectors.slice(districtDirectorStartIndex, districtDirectorEndIndex);

    const directorTotalPages = Math.ceil(filteredDirectors.length / itemsPerPage);
    const directorStartIndex = directorPage * itemsPerPage;
    const directorEndIndex = directorStartIndex + itemsPerPage;
    const currentDirectors = filteredDirectors.slice(directorStartIndex, directorEndIndex);

    const consultantTotalPages = Math.ceil(filteredConsultants.length / itemsPerPage);
    const consultantStartIndex = consultantPage * itemsPerPage;
    const consultantEndIndex = consultantStartIndex + itemsPerPage;
    const currentConsultants = filteredConsultants.slice(consultantStartIndex, consultantEndIndex);

    // Pagination handlers
    const goToPrevPage = (setter, totalPages) => {
        setter(prev => (prev - 1 + totalPages) % Math.max(totalPages, 1));
    };

    const goToNextPage = (setter, totalPages) => {
        setter(prev => (prev + 1) % Math.max(totalPages, 1));
    };

    // Reset to first page when search changes
    React.useEffect(() => {
        setDistrictDirectorPage(0);
    }, [districtDirectorSearch]);

    React.useEffect(() => {
        setDirectorPage(0);
    }, [directorSearch]);

    React.useEffect(() => {
        setConsultantPage(0);
    }, [consultantSearch]);

    // Render paginated list component
    const renderPaginatedList = (items, currentItems, totalPages, currentPage, setPage, search, setSearch, searchPlaceholder, title, description, onMemberSelect, tabType) => {
        return (
            <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-center mb-6">
                    <div className="col-span-1 lg:col-span-6">
                        <h2 className="text-2xl font-bold text-gray-900">{title}</h2>
                        <p className="text-gray-600">{description}</p>
                    </div>
                    <div className="col-span-1 lg:col-span-6">
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={searchPlaceholder}
                            className="w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                        />
                    </div>
                </div>
                
                {items.length === 0 ? (
                    <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                        Nenhum item encontrado.
                    </div>
                ) : (
                    <div className="relative">
                        {/* Mobile layout (<md): Vertical stack with arrows above */}
                        <div className="md:hidden">
                            {/* Mobile arrows - only show if more than itemsPerPage */}
                            {items.length > itemsPerPage && (
                                <div className="flex justify-center gap-4 mb-6">
                                    <button 
                                        onClick={() => goToPrevPage(setPage, totalPages)} 
                                        className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                        aria-label="Página anterior"
                                        disabled={totalPages <= 1}
                                    >
                                        <ChevronLeft className="w-12 h-12" />
                                    </button>
                                    <button 
                                        onClick={() => goToNextPage(setPage, totalPages)} 
                                        className="p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                        aria-label="Próxima página"
                                        disabled={totalPages <= 1}
                                    >
                                        <ChevronRight className="w-12 h-12" />
                                    </button>
                                </div>
                            )}
                            
                            {/* Items grid - single column on mobile */}
                            <div className="grid grid-cols-1 gap-6">
                                {currentItems.map(item => {
                                    // Use pre-calculated values from backend for directors and district directors
                                    if (item.role_name === 'TeamDirector' || item.role_name === 'JuniorDistrictDirector') {
                                        return (
                                            <TeamMemberCard
                                                key={item.id}
                                                member={item}
                                                onMemberSelect={() => onMemberSelect(item.id, tabType)}
                                                highlightDirector={item.role_name === 'TeamDirector'}
                                                userRole={userRole}
                                                isConsultantsPage={tabType === 'consultants'}
                                                individualApi={item.individual_api}
                                                apiOverride={item.api_goal}
                                            />
                                        );
                                    }
                                    
                                    // Default for consultants
                                    return (
                                        <TeamMemberCard
                                            key={item.id}
                                            member={item}
                                            onMemberSelect={() => onMemberSelect(item.id, tabType)}
                                            highlightDirector={false}
                                            userRole={userRole}
                                            isConsultantsPage={tabType === 'consultants'}
                                        />
                                    );
                                })}
                            </div>
                        </div>

                        {/* Desktop layout (>=md): Horizontal carousel with arrows on edges */}
                        <div className="hidden md:block">
                            {items.length > itemsPerPage ? (
                                <div className="flex items-center gap-6">
                                    {/* Left arrow - positioned on left edge */}
                                    <button 
                                        onClick={() => goToPrevPage(setPage, totalPages)} 
                                        className="flex-shrink-0 p-2 text-lf-blue hover:lf-blue-hover transition-colors"
                                        aria-label="Página anterior"
                                        disabled={totalPages <= 1}
                                    >
                                        <ChevronLeft className="w-12 h-12" />
                                    </button>
                                    
                                    {/* Items grid container */}
                                    <div className="flex-1">
                                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6">
                                            {currentItems.map(item => {
                                                // Use pre-calculated values from backend for directors and district directors
                                                if (item.role_name === 'TeamDirector' || item.role_name === 'JuniorDistrictDirector') {
                                                    return (
                                                        <TeamMemberCard
                                                            key={item.id}
                                                            member={item}
                                                            onMemberSelect={() => onMemberSelect(item.id, tabType)}
                                                            highlightDirector={item.role_name === 'TeamDirector'}
                                                            userRole={userRole}
                                                            isConsultantsPage={tabType === 'consultants'}
                                                            individualApi={item.individual_api}
                                                            apiOverride={item.api_goal}
                                                        />
                                                    );
                                                }
                                                
                                                // Default for consultants
                                                return (
                                                    <TeamMemberCard
                                                        key={item.id}
                                                        member={item}
                                                        onMemberSelect={() => onMemberSelect(item.id, tabType)}
                                                        highlightDirector={false}
                                                        userRole={userRole}
                                                        isConsultantsPage={tabType === 'consultants'}
                                                    />
                                                );
                                            })}
                                        </div>
                                    </div>
                                    
                                    {/* Right arrow - positioned on right edge */}
                                    <button 
                                        onClick={() => goToNextPage(setPage, totalPages)} 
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
                                    {currentItems.map(item => {
                                        // Use pre-calculated values from backend for directors and district directors
                                        if (item.role_name === 'TeamDirector' || item.role_name === 'JuniorDistrictDirector') {
                                            return (
                                                <TeamMemberCard
                                                    key={item.id}
                                                    member={item}
                                                    onMemberSelect={() => onMemberSelect(item.id, tabType)}
                                                    highlightDirector={item.role_name === 'TeamDirector'}
                                                    userRole={userRole}
                                                    isConsultantsPage={tabType === 'consultants'}
                                                    individualApi={item.individual_api}
                                                    apiOverride={item.api_goal}
                                                />
                                            );
                                        }
                                        
                                        // Default for consultants
                                        return (
                                            <TeamMemberCard
                                                key={item.id}
                                                member={item}
                                                onMemberSelect={() => onMemberSelect(item.id, tabType)}
                                                highlightDirector={false}
                                                userRole={userRole}
                                                isConsultantsPage={tabType === 'consultants'}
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
                                                onClick={() => setPage(i)}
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
        );
    };

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            <div className="flex justify-end">
                <NavButton label="Diretores de Distrito" path="performance.analysis-district-directors" active={reference === 'district-directors'} />
                <NavButton label="Diretores" path="performance.analysis-directors" active={reference === 'directors'} />
                <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'consultants'} />
                <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
            </div>

            {/* District Directors Tab */}
            {reference === 'district-directors' && (
                selectedMember ? (
                    (() => {
                        // Build district director-scoped stats
                        const districtDirectorId = selectedMember.id;
                        
                        // Get team directors under this district director
                        const districtDirectorDirectors = teamMembers.filter(m => m.role_name === 'TeamDirector' && m.supervisor_id === districtDirectorId);
                        
                        // Get consultants under each team director
                        const allConsultantsUnderDistrictDirector = [];
                        districtDirectorDirectors.forEach(teamDirector => {
                            const consultantsUnderThisDirector = teamMembers.filter(m => 
                                m.role_name === 'Consultant' && m.supervisor_id === teamDirector.id
                            );
                            allConsultantsUnderDistrictDirector.push(...consultantsUnderThisDirector);
                        });
                        
                        const submittedConsultants = allConsultantsUnderDistrictDirector.filter(c => !!c.current_performance);
                        const submittedDirectors = districtDirectorDirectors.filter(d => !!d.current_performance);
                        
                        // Combined team objectives (district director + directors + consultants)
                        const scopedObjectives = {
                            api: submittedConsultants.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0) +
                                 submittedDirectors.reduce((sum, d) => sum + (parseFloat(d.current_performance?.api) || 0), 0) +
                                 (parseFloat(selectedMember.current_performance?.api) || 0),
                            rgpds: submittedConsultants.reduce((sum, c) => sum + (parseInt(c.current_performance?.rgpds) || 0), 0) +
                                   submittedDirectors.reduce((sum, d) => sum + (parseInt(d.current_performance?.rgpds) || 0), 0) +
                                   (parseInt(selectedMember.current_performance?.rgpds) || 0),
                            recruitment: allConsultantsUnderDistrictDirector.filter(c => {
                                if (!c.register_date) return false;
                                const registerDate = new Date(c.register_date);
                                return registerDate.getFullYear() === parseInt(currentYear) && 
                                       registerDate.getMonth() + 1 === parseInt(currentMonth);
                            }).length,
                        };
                        
                        // TOP 3 DIRETORES DE DISTRITO - use global top performers
                        const districtDirectorsWithPerformance = globalTopPerformers ? globalTopPerformers.map(performer => ({
                            id: performer.id,
                            api: parseFloat(performer.api) || 0,
                            user: { id: performer.user.id, name: performer.user.name }
                        })) : [];
                        
                        const scopedMonthly = { api_variance: 0, rgpds_variance: 0 };
                        
                        return (
                            <TeamList
                                teamMembers={teamMembers}
                                topPerformers={districtDirectorsWithPerformance}
                                teamObjectives={scopedObjectives}
                                monthlyComparison={scopedMonthly}
                                selectedMember={selectedMember}
                                selectedMemberPerformance={selectedMemberPerformance}
                                currentYear={currentYear}
                                currentMonth={currentMonth}
                                userRole={userRole}
                                showDirectorsDropdown={true}
                                showDistrictDirectorsTop3={true}
                                allDirectors={districtDirectors}
                                onDirectorSelect={(id) => handleMemberSelect(id, 'district-directors')}
                                isViewingAsSupervisor={isViewingAsSupervisor}
                                auth={auth}
                                isConsultantsPage={reference === 'consultants'}
                                reference={reference}
                            />
                        );
                    })()
                ) : (
                    renderPaginatedList(
                        filteredDistrictDirectors,
                        currentDistrictDirectors,
                        districtDirectorTotalPages,
                        districtDirectorPage,
                        setDistrictDirectorPage,
                        districtDirectorSearch,
                        setDistrictDirectorSearch,
                        "Procurar diretor de distrito por nome...",
                        "Seleciona o diretor de distrito que queres avaliar",
                        "O API indicado é o total da equipa",
                        handleMemberSelect,
                        'district-directors'
                    )
                )
            )}

            {/* Directors Tab */}
            {reference === 'directors' && (
                selectedMember ? (
                    (() => {
                        // Build director-scoped stats
                        const directorId = selectedMember.id;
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
                        
                        // TOP 3 DIRETORES DE EQUIPA - use global top performers
                        const directorsWithPerformance = globalTopPerformers ? globalTopPerformers.map(performer => ({
                            id: performer.id,
                            api: parseFloat(performer.api) || 0,
                            user: { id: performer.user.id, name: performer.user.name }
                        })) : [];
                        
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
                                allDirectors={directors}
                                onDirectorSelect={(id) => handleMemberSelect(id, 'directors')}
                                isViewingAsSupervisor={isViewingAsSupervisor}
                                auth={auth}
                                isConsultantsPage={reference === 'consultants'}
                                reference={reference}
                            />
                        );
                    })()
                ) : (
                    renderPaginatedList(
                        filteredDirectors,
                        currentDirectors,
                        directorTotalPages,
                        directorPage,
                        setDirectorPage,
                        directorSearch,
                        setDirectorSearch,
                        "Procurar diretor por nome...",
                        "Seleciona o diretor que queres avaliar",
                        "O API indicado é o total da equipa",
                        handleMemberSelect,
                        'directors'
                    )
                )
            )}

            {/* Consultants Tab */}
            {reference === 'consultants' && (
                selectedMember ? (
                    (() => {
                        // Build consultant-scoped stats - get team objectives from the director who supervises this consultant
                        const consultantSupervisorId = selectedMember.supervisor_id;
                        const consultantDirector = teamMembers.find(m => m.id === consultantSupervisorId && m.role_name === 'TeamDirector');
                        
                        let scopedObjectives = {
                            api: parseFloat(selectedMember.current_performance?.api) || 0,
                            rgpds: parseInt(selectedMember.current_performance?.rgpds) || 0,
                        };
                        
                        // If we found the director, calculate team objectives
                        if (consultantDirector) {
                            // Get all consultants under this director
                            const directorConsultants = teamMembers.filter(m => 
                                m.role_name === 'Consultant' && m.supervisor_id === consultantSupervisorId
                            );
                            
                            // Calculate team totals
                            const teamApi = directorConsultants.reduce((sum, consultant) => {
                                return sum + (parseFloat(consultant.current_performance?.api) || 0);
                            }, 0);
                            
                            const teamRgpds = directorConsultants.reduce((sum, consultant) => {
                                return sum + (parseInt(consultant.current_performance?.rgpds) || 0);
                            }, 0);
                            
                            scopedObjectives = {
                                api: teamApi,
                                rgpds: teamRgpds,
                            };
                        }
                        
                        // TOP 3 CONSULTORES - use global top performers
                        const consultantsWithPerformance = globalTopPerformers ? globalTopPerformers.map(performer => ({
                            id: performer.id,
                            api: parseFloat(performer.api) || 0,
                            user: { id: performer.user.id, name: performer.user.name }
                        })) : [];
                        
                        const scopedMonthly = { api_variance: 0, rgpds_variance: 0 };
                        
                        return (
                            <TeamList
                                teamMembers={teamMembers}
                                topPerformers={consultantsWithPerformance}
                                teamObjectives={scopedObjectives}
                                monthlyComparison={scopedMonthly}
                                selectedMember={selectedMember}
                                selectedMemberPerformance={selectedMemberPerformance}
                                currentYear={currentYear}
                                currentMonth={currentMonth}
                                userRole={userRole}
                                showConsultantsTop3={true}
                                consultantDirector={consultantDirector}
                                allConsultants={consultants}
                                isViewingAsSupervisor={isViewingAsSupervisor}
                                auth={auth}
                                isConsultantsPage={reference === 'consultants'}
                                reference={reference}
                            />
                        );
                    })()
                ) : (
                    renderPaginatedList(
                        filteredConsultants,
                        currentConsultants,
                        consultantTotalPages,
                        consultantPage,
                        setConsultantPage,
                        consultantSearch,
                        setConsultantSearch,
                        "Procurar consultor por nome...",
                        "Seleciona o consultor que queres avaliar",
                        "Clica nas setas para rolar entre consultores",
                        handleMemberSelect,
                        'consultants'
                    )
                )
            )}

            {/* Personal Tab */}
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
