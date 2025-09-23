import PerformanceAnalysis from "./Display";
import TopPerformersList from "./TopPerformersList";
import TeamObjectivesGauge from "./TeamObjectivesGauge";

export default function TeamMemberIndividualView({ 
    teamMember, 
    performance, 
    topPerformers, 
    teamObjectives, 
    monthlyComparison, 
    currentYear, 
    currentMonth,
    readonly = true,
    teamMembers = [],
    onBackToList,
    onMemberChange
}) {

    const getInitials = (name) => {
        return name.split(' ').map(word => word[0]).join('').toUpperCase().slice(0, 2);
    };

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
                
                {/* Left Side - Individual Performance */}
                <div className="lg:col-span-2 space-y-6">
                    
                    {/* Back Button & Navigation */}
                    <div className="flex items-center justify-between mb-6">
                        <button 
                            onClick={onBackToList}
                            className="inline-flex items-center px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500"
                        >
                            <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                            </svg>
                            Voltar à lista
                        </button>

                        {/* Member Dropdown */}
                        <div className="flex items-center space-x-4">
                            <select
                                value={teamMember.id}
                                onChange={(e) => onMemberChange(e.target.value)}
                                className="border-gray-300 rounded-md shadow-sm focus:border-indigo-300 focus:ring focus:ring-indigo-200 focus:ring-opacity-50"
                            >
                                {teamMembers.map((member) => (
                                    <option key={member.id} value={member.id}>
                                        {member.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    {/* Performance Analysis Form */}
                    <PerformanceAnalysis
                        team={false}
                        currentAnalysis={performance}
                        currentMonth={currentMonth}
                        currentYear={currentYear}
                        readonly={readonly}
                        isHistorical={false}
                        teamMember={teamMember}
                    />
                </div>

                {/* Right Side - Team Stats */}
                <div className="space-y-6">
                    
                    {/* Top Performers */}
                    <div className="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                        <TopPerformersList topPerformers={topPerformers} />
                    </div>

                    {/* Team Objectives */}
                    <div className="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                        <TeamObjectivesGauge 
                            teamObjectives={teamObjectives}
                            monthlyComparison={monthlyComparison}
                        />
                    </div>
                </div>
            </div>
        </div>
    );
}
