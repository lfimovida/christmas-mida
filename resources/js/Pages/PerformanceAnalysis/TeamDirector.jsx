import React from "react";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import AnalisePerformancePessoal from "@/Components/PerformanceAnalysis/Display";
import NavButton from "@/Components/Dashboard/NavButton";
import TeamList from "@/Components/PerformanceAnalysis/TeamList";
import TeamMemberCard from "@/Components/PerformanceAnalysis/TeamMemberCard";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { router } from "@inertiajs/react";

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
            route('performance.analysis-consultants', { member: memberId, year: currentYear, month: currentMonth }),
            {},
            { preserveScroll: false, preserveState: true }
        );
    };

    const consultants = React.useMemo(() => teamMembers.filter(m => m.role_name === 'Consultant'), [teamMembers]);
    
    const [consultantSearch, setConsultantSearch] = React.useState('');
    const [currentPage, setCurrentPage] = React.useState(0);
    
    const filteredConsultants = React.useMemo(() => {
        if (!consultantSearch) return consultants;
        const q = (consultantSearch || '').toLowerCase();
        return consultants.filter(c => (c.name || '').toLowerCase().includes(q));
    }, [consultants, consultantSearch]);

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

    const totalPages = Math.ceil(filteredConsultants.length / itemsPerPage);
    const startIndex = currentPage * itemsPerPage;
    const endIndex = startIndex + itemsPerPage;
    const currentConsultants = filteredConsultants.slice(startIndex, endIndex);

    const goToPrevPage = () => {
        setCurrentPage(prev => (prev - 1 + totalPages) % Math.max(totalPages, 1));
    };

    const goToNextPage = () => {
        setCurrentPage(prev => (prev + 1) % Math.max(totalPages, 1));
    };

    // Reset to first page when search changes
    React.useEffect(() => {
        setCurrentPage(0);
    }, [consultantSearch]);

    // Render mobile navigation options for TeamDirector
    const renderMobileOptions = () => {
        return [
            { value: 'team', label: 'Consultores', path: '/analise-performance/consultores' },
            { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
        ];
    };

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            {/* Desktop Navigation - xl and above */}
            <div className="hidden xl:flex justify-end">
                <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'team'} />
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

            {reference === 'team' ? (
                selectedMember ? (
                    (() => {
                        // Determine the director of the selected member (if member is a director, it's themself)
                        const directorId = selectedMember.role_name === 'TeamDirector' ? selectedMember.id : selectedMember.supervisor_id;
                        // Consultants under this director
                        const directorConsultants = teamMembers.filter(m => m.role_name === 'Consultant' && m.supervisor_id === directorId);
                        const submittedConsultants = directorConsultants.filter(c => !!c.current_performance);

                        // Objectives limited to this team (consultants only)
                        const scopedObjectives = {
                            api: submittedConsultants.reduce((sum, c) => sum + (parseFloat(c.current_performance?.api) || 0), 0),
                            rgpds: submittedConsultants.reduce((sum, c) => sum + (parseInt(c.current_performance?.rgpds) || 0), 0)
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
                                auth={auth}
                                reference={reference}
                            />
                        );
                    })()
                ) : (
                    <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
                        <div className="grid grid-cols-1 lg:grid-cols-12 gap-4 items-center mb-6">
                            <div className="col-span-1 lg:col-span-6">
                                <h2 className="text-2xl font-bold text-gray-900">Seleciona o consultor que queres avaliar</h2>
                                <p className="text-gray-600">Clica nas setas para rolar entre consultores</p>
                            </div>
                            <div className="col-span-1 lg:col-span-6">
                                <input
                                    type="text"
                                    value={consultantSearch}
                                    onChange={(e) => setConsultantSearch(e.target.value)}
                                    placeholder="Procurar consultor por nome..."
                                    className="w-full px-4 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                                />
                            </div>
                        </div>
                        
                        {filteredConsultants.length === 0 ? (
                            <div className="p-8 rounded-2xl border border-dashed border-gray-300 text-center text-gray-500">
                                Nenhum consultor encontrado.
                            </div>
                        ) : (
                            <div className="relative">
                                {/* Mobile layout (<md): Vertical stack with arrows above */}
                                <div className="md:hidden">
                                    {/* Mobile arrows - only show if more than itemsPerPage */}
                                    {filteredConsultants.length > itemsPerPage && (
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
                                    
                                    {/* Consultants grid - single column on mobile */}
                                    <div className="grid grid-cols-1 gap-6">
                                        {currentConsultants.map(consultant => (
                                            <TeamMemberCard
                                                key={consultant.id}
                                                member={consultant}
                                                onMemberSelect={() => handleMemberSelect(consultant.id)}
                                                highlightDirector={false}
                                                userRole={userRole}
                                            />
                                        ))}
                                    </div>
                                </div>

                                {/* Desktop layout (>=md): Horizontal carousel with arrows on edges */}
                                <div className="hidden md:block">
                                    {filteredConsultants.length > itemsPerPage ? (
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
                                            
                                            {/* Consultants grid container */}
                                            <div className="flex-1">
                                                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6">
                                                    {currentConsultants.map(consultant => (
                                                        <TeamMemberCard
                                                            key={consultant.id}
                                                            member={consultant}
                                                            onMemberSelect={() => handleMemberSelect(consultant.id)}
                                                            highlightDirector={false}
                                                            userRole={userRole}
                                                        />
                                                    ))}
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
                                            {currentConsultants.map(consultant => (
                                                <TeamMemberCard
                                                    key={consultant.id}
                                                    member={consultant}
                                                    onMemberSelect={() => handleMemberSelect(consultant.id)}
                                                    highlightDirector={false}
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
                )
            ) : (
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
