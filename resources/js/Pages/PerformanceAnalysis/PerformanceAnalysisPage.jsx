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
        if (reference === 'pessoal') return 'pessoal';
        if (reference === 'equipa') return 'equipa';
        return userRole === 'Consultant' ? 'pessoal' : 'equipa';
    });

    // Handle tab change with route navigation
    const handleTabChange = (newTab) => {
        setActiveTab(newTab);

        // Navigate to appropriate route
        if (newTab === 'equipa') {
            router.get(route('performance.analysis.equipa'), {}, {
                preserveScroll: false,
                preserveState: true,
                replace: true
            });
        } else if (newTab === 'pessoal') {
            router.get(route('performance.analysis.pessoal'), {}, {
                preserveScroll: false,
                preserveState: true,
                replace: true
            });
        }
    };

    return (
        <AnalisePerformanceLayout auth={auth} news={true}>
            {/* Desktop Navigation - lg and above */}
            <div className="hidden lg:flex justify-end">
                {userRole !== 'Consultant' && (
                    <div
                        onClick={() => handleTabChange('equipa')}
                        className={`
                            cursor-pointer py-3 text-xs px-10 flex justify-center
                            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none ml-4
                            ${activeTab === 'equipa' ? "bg-white font-black" : "bg-gray-200"}
                            text-lf-blue
                        `}
                    >
                        Equipa
                    </div>
                )}
                {(userRole !== 'CEO' && userRole !== 'Consultant') && (
                    <div
                        onClick={() => handleTabChange('pessoal')}
                        className={`
                            cursor-pointer py-3 text-xs px-10 flex justify-center
                            text-center uppercase rounded-2xl rounded-br-none rounded-bl-none ml-4
                            ${activeTab === 'pessoal' ? "bg-white font-black" : "bg-gray-200"}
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
                        <option value="equipa">Equipa</option>
                    )}
                    {(userRole !== 'CEO' && userRole !== 'Consultant') && (
                        <option value="pessoal">Pessoal</option>
                    )}
                </select>
            </div>

            {/* Team Tab Content */}
            {activeTab === 'equipa' && (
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

            {/* Personal Tab Content */}
            {activeTab === 'pessoal' && (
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
