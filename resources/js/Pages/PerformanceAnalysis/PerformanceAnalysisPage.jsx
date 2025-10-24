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
    // State for tab management
    const [activeTab, setActiveTab] = React.useState(() => {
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
            {/* Desktop Navigation - lg and above */}
            <div className="hidden lg:flex justify-end">
                {userRole !== 'Consultant' && (
                    <div
                        onClick={() => handleTabChange('team')}
                        className={`
                            cursor-pointer py-3 text-xs px-10 flex justify-center
                            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none ml-4
                            ${activeTab === 'team' ? "bg-white font-black" : "bg-gray-200"}
                            text-lf-blue
                        `}
                    >
                        Equipa
                    </div>
                )}
                {(userRole !== 'CEO' && userRole !== 'Consultant') && (
                    <div
                        onClick={() => handleTabChange('personal')}
                        className={`
                            cursor-pointer py-3 text-xs px-10 flex justify-center
                            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none ml-4
                            ${activeTab === 'personal' ? "bg-white font-black" : "bg-gray-200"}
                            text-lf-blue
                        `}
                    >
                        Pessoal
                    </div>
                )}
            </div>

            {/* Mobile Navigation - lg and below */}
            <div className="lg:hidden flex justify-end mb-4">
                <select
                    value={activeTab}
                    onChange={(e) => handleTabChange(e.target.value)}
                    className="px-4 py-2 border border-gray-300 rounded-lg bg-white text-gray-700 focus:outline-none focus:ring-2 focus:ring-lf-blue focus:border-transparent min-w-[200px]"
                >
                    {userRole !== 'Consultant' && (
                        <option value="team">Equipa</option>
                    )}
                    {(userRole !== 'CEO' && userRole !== 'Consultant') && (
                        <option value="personal">Pessoal</option>
                    )}
                </select>
            </div>

            {/* Team Tab Content */}
            {activeTab === 'team' && (
                <div className="bg-white rounded-3xl rounded-tr-none">
                    {isLoading ? (
                        <div className="flex flex-col items-center justify-center py-20 min-h-[600px]">
                            <div className="animate-spin rounded-full h-16 w-16 border-t-4 border-lf-blue border-solid mb-4"></div>
                            <span className="text-lf-blue text-lg font-medium">Carregando dados...</span>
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
                <div className="p-6 lg:py-12 lg:px-12 bg-white rounded-3xl rounded-tr-none">
                    <PersonalAnalysis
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
