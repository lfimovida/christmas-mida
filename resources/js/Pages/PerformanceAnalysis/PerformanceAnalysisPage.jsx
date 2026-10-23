import React from "react";
import { router } from "@inertiajs/react";
import AnalisePerformanceLayout from "@/Layouts/AnalisePerformanceLayout";
import PersonalAnalysis from "@/Components/PerformanceAnalysis/PersonalAnalysis";
import TeamAnalysis from "@/Components/PerformanceAnalysis/TeamAnalysis";

export default function PerformanceAnalysisPage({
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
    consultants = [],
    coordinators = [],
    operationsDirector = []
}) {
    // Check if user is in mock mode (Trainee)
    const isMockMode = auth?.user?.roles?.some(role => role.name === 'Trainee' || role === 'Trainee') || false;
    
    // State for tab management
    const [activeTab, setActiveTab] = React.useState(() => {
        // Trainees should always use 'personal' tab
        if (isMockMode) return 'personal';
        // Use reference prop if provided, otherwise default based on user role
        if (reference === 'personal') return 'personal';
        if (reference === 'team') return 'team';
        return userRole === 'Consultant' ? 'personal' : 'team';
    });

    // State for loading
    const [isLoading, setIsLoading] = React.useState(false);

    // Handle tab change with route navigation
    const handleTabChange = (newTab) => {
        setActiveTab(newTab);
        setIsLoading(true);

        // Navigate to appropriate route
        if (newTab === 'team') {
            router.get(route('performance.analysis.team'), {}, {
                preserveScroll: false,
                preserveState: true,
                replace: true,
                onFinish: () => setIsLoading(false)
            });
        } else if (newTab === 'personal') {
            router.get(route('performance.analysis.personal'), {}, {
                preserveScroll: false,
                preserveState: true,
                replace: true,
                onFinish: () => setIsLoading(false)
            });
        }
    };

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            {/* Mock Mode Banner */}
            {isMockMode && (
                <div className="mb-6 mt-4 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                    <div className="flex items-center gap-2 mb-2">
                        <span className="text-2xl">⚠️</span>
                        <h3 className="text-lg font-black text-orange-800 uppercase">
                            Modo de Treino
                        </h3>
                    </div>
                    <p className="text-sm text-orange-700">
                        <strong>Dados não são reais.</strong> Todas as ações neste modo são simuladas e não afetarão dados reais do sistema.
                    </p>
                </div>
            )}
            
            {/* Desktop Navigation - lg and above */}
            <div className="flex justify-end mt-4">
                {userRole !== 'Consultant' && !isMockMode && (
                    <div
                        onClick={() => handleTabChange('team')}
                        className={`
                            cursor-pointer py-3 text-xs px-10 flex justify-center
                            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none ml-4
                            ${activeTab === 'team' ? "bg-white font-black" : "bg-primary-light"}
                            text-primary
                        `}
                    >
                        Equipa
                    </div>
                )}
                {(userRole !== 'CEO') && (
                    <div
                        onClick={() => handleTabChange('personal')}
                        className={`
                            cursor-pointer py-3 text-xs px-10 flex justify-center
                            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none ml-4
                            ${activeTab === 'personal' ? "bg-white font-black" : "bg-primary-light"}
                            text-primary
                        `}
                    >
                        Pessoal
                    </div>
                )}
            </div>

            {/* Team Tab Content */}
            {activeTab === 'team' && (
                <div className="bg-white rounded-2xl rounded-tr-none">
                    {isLoading ? (
                        <div className="flex flex-col items-center justify-center py-20 min-h-[600px]">
                            <div className="animate-spin rounded-full h-16 w-16 border-t-4 border-primary border-solid mb-4"></div>
                            <span className="text-primary text-lg font-medium">Carregando dados...</span>
                        </div>
                    ) : (
                        <TeamAnalysis
                            teamMembers={teamMembers}
                            selectedMember={selectedMember}
                            selectedMemberPerformance={selectedMemberPerformance}
                            userRole={userRole}
                            globalTopPerformers={globalTopPerformers}
                            isViewingAsSupervisor={isViewingAsSupervisor}
                            districtDirectors={districtDirectors}
                            directors={directors}
                            consultants={consultants}
                            coordinators={coordinators}
                            operationsDirector={operationsDirector}
                            currentYear={currentYear}
                            currentMonth={currentMonth}
                            auth={auth}
                            reference={reference}
                        />
                    )}
                </div>
            )}

            {/* Personal Tab Content */}
            {activeTab === 'personal' && (
                <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-2xl rounded-tr-none">
                    <PersonalAnalysis
                        currentAnalysis={currentAnalysis}
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                        readonly={readonly}
                        isHistorical={isHistorical}
                        auth={auth}
                    />
                </div>
            )}
        </AnalisePerformanceLayout>
    );
}
