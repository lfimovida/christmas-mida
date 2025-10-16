import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import PerformanceAnalysis from "@/Components/PerformanceAnalysis/Display";
import NavButton from "@/Components/Dashboard/NavButton";
import TeamList from "@/Components/PerformanceAnalysis/TeamList";
import { router } from "@inertiajs/react";

export default function AnalisePerfromanceDefault({ 
    auth, 
    reference, 
    currentAnalysis, 
    currentMonth, 
    currentYear, 
    readonly = false, 
    isHistorical = false,
    // Team data for EQUIPA tab
    teamMembers = [],
    topPerformers = [],
    teamObjectives = { api: 0, rgpds: 0, recruitment: 0 },
    monthlyComparison = { api_variance: 0, rgpds_variance: 0 },
    selectedMember = null,
    selectedMemberPerformance = null,
    userRole
}) {
    // Render NavButtons based on user role
    const renderNavButtons = () => {
        switch (userRole) {
            case 'Consultant':
                return (
                    <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
                );
            
            case 'TeamDirector':
                return (
                    <>
                        <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'team'} />
                        <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
                    </>
                );
            
            case 'JuniorDistrictDirector':
                return (
                    <>
                        <NavButton label="Diretores" path="performance.analysis-directors" active={reference === 'directors'} />
                        <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'consultants'} />
                        <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
                    </>
                );
            
            case 'Coordinator':
                return (
                    <>
                        <NavButton label="Diretores de Distrito" path="performance.analysis-district-directors" active={reference === 'district-directors'} />
                        <NavButton label="Diretores" path="performance.analysis-directors" active={reference === 'directors'} />
                        <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'consultants'} />
                        <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
                    </>
                );
            
            case 'OperationsDirector':
                return (
                    <>
                        <NavButton label="Coordenadores" path="performance.analysis-coordinators" active={reference === 'coordinators'} />
                        <NavButton label="Diretores de Distrito" path="performance.analysis-district-directors" active={reference === 'district-directors'} />
                        <NavButton label="Diretores" path="performance.analysis-directors" active={reference === 'directors'} />
                        <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'consultants'} />
                        <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
                    </>
                );
            
            case 'CEO':
                return (
                    <>
                        <NavButton label="Diretor de Operações" path="performance.analysis-operations-director" active={reference === 'operations-director'} />
                        <NavButton label="Coordenadores" path="performance.analysis-coordinators" active={reference === 'coordinators'} />
                        <NavButton label="Diretores de Distrito" path="performance.analysis-district-directors" active={reference === 'district-directors'} />
                        <NavButton label="Diretores" path="performance.analysis-directors" active={reference === 'directors'} />
                        <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'consultants'} />
                    </>
                );
            
            default:
                // Fallback for unknown roles - show basic options
                return (
                    <>
                        <NavButton label="Consultores" path="performance.analysis-consultants" active={reference === 'team'} />
                        <NavButton label="Pessoal" path="performance.analysis-personal" active={reference === 'personal'} />
                    </>
                );
        }
    };

    // Render mobile navigation options based on user role
    const renderMobileOptions = () => {
        const options = [];
        
        switch (userRole) {
            case 'Consultant':
                options.push({ value: 'personal', label: 'Pessoal', path: '/analise-performance' });
                break;
            
            case 'TeamDirector':
                options.push(
                    { value: 'team', label: 'Consultores', path: '/analise-performance/consultores' },
                    { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
                );
                break;
            
            case 'JuniorDistrictDirector':
                options.push(
                    { value: 'directors', label: 'Diretores', path: '/analise-performance/diretores' },
                    { value: 'consultants', label: 'Consultores', path: '/analise-performance/consultores' },
                    { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
                );
                break;
            
            case 'Coordinator':
                options.push(
                    { value: 'district-directors', label: 'Diretores de Distrito', path: '/analise-performance/diretores-distrito' },
                    { value: 'directors', label: 'Diretores', path: '/analise-performance/diretores' },
                    { value: 'consultants', label: 'Consultores', path: '/analise-performance/consultores' },
                    { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
                );
                break;
            
            case 'OperationsDirector':
                options.push(
                    { value: 'coordinators', label: 'Coordenadores', path: '/analise-performance/coordenadores' },
                    { value: 'district-directors', label: 'Diretores de Distrito', path: '/analise-performance/diretores-distrito' },
                    { value: 'directors', label: 'Diretores', path: '/analise-performance/diretores' },
                    { value: 'consultants', label: 'Consultores', path: '/analise-performance/consultores' },
                    { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
                );
                break;
            
            case 'CEO':
                options.push(
                    { value: 'operations-director', label: 'Diretor de Operações', path: '/analise-performance/diretor-operacoes' },
                    { value: 'coordinators', label: 'Coordenadores', path: '/analise-performance/coordenadores' },
                    { value: 'district-directors', label: 'Diretores de Distrito', path: '/analise-performance/diretores-distrito' },
                    { value: 'directors', label: 'Diretores', path: '/analise-performance/diretores' },
                    { value: 'consultants', label: 'Consultores', path: '/analise-performance/consultores' }
                );
                break;
            
            default:
                // Fallback for unknown roles
                options.push(
                    { value: 'team', label: 'Consultores', path: '/analise-performance/consultores' },
                    { value: 'personal', label: 'Pessoal', path: '/analise-performance' }
                );
                break;
        }
        
        return options;
    };

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            {/* Desktop Navigation - xl and above */}
            <div className="hidden xl:flex justify-end">
                {renderNavButtons()}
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
                    auth={auth}
                    reference={reference}
                />
            ) : (
                <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
                    <PerformanceAnalysis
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
