import { Link } from "@inertiajs/react";
import PerformanceAnalysis from "./Display";
import TopPerformersList from "./TopPerformersList";
import TeamObjectivesGauge from "./TeamObjectivesGauge";
import PerformanceDatePicker from "./DatePicker";
import LoadingSpinner from "./LoadingSpinner";

export default function IndividualTeamMemberView({ 
    teamMember, 
    performance, 
    topPerformers, 
    teamObjectives, 
    monthlyComparison, 
    currentYear, 
    currentMonth,
    readonly = true,
    isTeamView = false 
}) {
    const handleDateChange = (year, month) => {
        window.location.href = route('performance.team-member-historical', { 
            userId: teamMember.id, 
            year, 
            month 
        });
    };

    const getInitials = (name) => {
        return name.split(' ').map(word => word[0]).join('').toUpperCase().slice(0, 2);
    };

    return (
        <div className="min-h-screen bg-gray-50">
            <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
                    
                    {/* Left Side - Individual Performance */}
                    <div className="lg:col-span-2 space-y-6">
                        
                        {/* Back Button & Navigation */}
                        <div className="flex items-center justify-between">
                            <Link 
                                href={route('performance.analysis-team')}
                                className="inline-flex items-center px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-md hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-blue-500"
                            >
                                <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15 19l-7-7 7-7" />
                                </svg>
                                Voltar à lista
                            </Link>

                            {/* Date Picker */}
                            <div className="flex items-center space-x-4">
                                <PerformanceDatePicker
                                    currentYear={currentYear}
                                    currentMonth={currentMonth}
                                    onDateChange={handleDateChange}
                                />
                            </div>
                        </div>

                        {/* Team Member Info */}
                        <div className="bg-white rounded-lg shadow-sm border border-gray-200 p-6">
                            <div className="flex items-center space-x-4 mb-4">
                                {teamMember.photo ? (
                                    <img 
                                        src={teamMember.photo} 
                                        alt={teamMember.name}
                                        className="w-16 h-16 rounded-full object-cover"
                                    />
                                ) : (
                                    <div className="w-16 h-16 bg-blue-500 rounded-full flex items-center justify-center text-white font-bold text-xl">
                                        {getInitials(teamMember.name)}
                                    </div>
                                )}
                                
                                <div>
                                    <h1 className="text-2xl font-bold text-gray-900">{teamMember.name}</h1>
                                    <p className="text-gray-600">{teamMember.role}</p>
                                    <p className="text-sm text-gray-500">{teamMember.email}</p>
                                </div>
                            </div>

                            {/* Performance Status */}
                            <div className="bg-gray-50 rounded-lg p-4">
                                <div className="flex items-center justify-between">
                                    <div>
                                        <h3 className="text-lg font-medium text-gray-900">Análise de Performance</h3>
                                        <p className="text-sm text-gray-600">
                                            {currentMonth}/{currentYear}
                                        </p>
                                    </div>
                                    
                                    <div className={`px-3 py-1 rounded-full text-sm font-medium ${
                                        performance 
                                            ? 'bg-green-100 text-green-800' 
                                            : 'bg-yellow-100 text-yellow-800'
                                    }`}>
                                        {performance ? '✓ Submetida' : '⏳ Pendente'}
                                    </div>
                                </div>
                                
                                {performance && (
                                    <div className="mt-3 text-xs text-gray-500">
                                        Última atualização: {new Date(performance.updated_at).toLocaleDateString('pt-PT')}
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Performance Analysis Form */}
                        <div className="bg-white rounded-lg shadow-sm border border-gray-200">
                            <PerformanceAnalysis
                                team={false}
                                currentAnalysis={performance}
                                currentMonth={currentMonth}
                                currentYear={currentYear}
                                readonly={readonly}
                                isHistorical={false}
                            />
                        </div>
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
        </div>
    );
}
