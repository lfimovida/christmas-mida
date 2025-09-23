import TeamMemberCard from "./TeamMemberCard";
import TeamMemberIndividualView from "./TeamMemberIndividualView";
import { useState } from "react";

export default function TeamList({ 
    teamMembers, 
    topPerformers, 
    teamObjectives, 
    monthlyComparison,
    selectedMember,
    selectedMemberPerformance,
    currentYear,
    currentMonth
}) {
    const [viewMode, setViewMode] = useState(selectedMember ? 'individual' : 'list');

    const handleMemberSelect = (memberId) => {
        const url = new URL(window.location);
        url.searchParams.set('member', memberId);
        window.history.pushState({}, '', url);
        window.location.reload();
    };

    const handleBackToList = () => {
        const url = new URL(window.location);
        url.searchParams.delete('member');
        window.history.pushState({}, '', url);
        window.location.reload();
    };
    // If a member is selected, show individual view
    if (selectedMember) {
        return (
            <TeamMemberIndividualView
                teamMember={selectedMember}
                performance={selectedMemberPerformance}
                topPerformers={topPerformers}
                teamObjectives={teamObjectives}
                monthlyComparison={monthlyComparison}
                teamMembers={teamMembers}
                currentYear={currentYear}
                currentMonth={currentMonth}
                readonly={true}
                onBackToList={handleBackToList}
                onMemberChange={handleMemberSelect}
            />
        );
    }

    if (teamMembers.length === 0) {
        return (
            <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none text-center">
                <div className="w-24 h-24 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-4">
                    <svg className="w-12 h-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197m13.5-9a2.5 2.5 0 11-5 0 2.5 2.5 0 015 0z" />
                    </svg>
                </div>
                <h3 className="text-lg font-medium text-gray-900 mb-2">Nenhum membro da equipa</h3>
                <p className="text-gray-500">Não tens membros da equipa para avaliar.</p>
            </div>
        );
    }

    return (
        <div className="py-12 px-12 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6">
            {/* Header */}
            <div className="text-center mb-4">
                <h2 className="text-2xl font-bold text-gray-900 mb-2">Seleciona a pessoa que queres avaliar</h2>
                <p className="text-gray-600">Clique numa pessoa para ver a sua análise de performance</p>
            </div>

            {/* Team Stats Summary */}
            <div className="bg-gradient-to-r from-blue-50 to-indigo-50 rounded-lg p-4 md:p-6">
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                    <div className="text-center">
                        <div className="text-2xl font-bold text-blue-600">
                            {parseFloat(teamObjectives.api).toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}€
                        </div>
                        <div className="text-sm text-gray-600">API Total</div>
                        {monthlyComparison.api_variance !== 0 && (
                            <div className={`text-xs ${monthlyComparison.api_variance > 0 ? 'text-green-600' : 'text-red-600'}`}>
                                {monthlyComparison.api_variance > 0 ? '+' : ''}{monthlyComparison.api_variance.toFixed(1)}% vs mês anterior
                            </div>
                        )}
                    </div>
                    
                    <div className="text-center">
                        <div className="text-2xl font-bold text-green-600">
                            {teamObjectives.rgpds}
                        </div>
                        <div className="text-sm text-gray-600">RGPDs Total</div>
                        {monthlyComparison.rgpds_variance !== 0 && (
                            <div className={`text-xs ${monthlyComparison.rgpds_variance > 0 ? 'text-green-600' : 'text-red-600'}`}>
                                {monthlyComparison.rgpds_variance > 0 ? '+' : ''}{monthlyComparison.rgpds_variance.toFixed(1)}% vs mês anterior
                            </div>
                        )}
                    </div>
                    
                    <div className="text-center">
                        <div className="text-2xl font-bold text-purple-600">
                            {teamMembers.length}
                        </div>
                        <div className="text-sm text-gray-600">Membros da Equipa</div>
                        <div className="text-xs text-gray-500">
                            {teamMembers.filter(m => m.has_submitted).length} submetidos
                        </div>
                    </div>
                </div>
            </div>

            {/* Top Performers Preview */}
            {topPerformers.length > 0 && (
                <div className="bg-yellow-50 rounded-lg p-4">
                    <h3 className="text-lg font-semibold text-yellow-800 mb-3">🏆 TOP 3 Performance</h3>
                    <div className="flex space-x-4">
                        {topPerformers.map((performer, index) => (
                            <div key={performer.id} className="flex items-center space-x-2">
                                <div className="w-8 h-8 bg-yellow-400 rounded-full flex items-center justify-center text-white font-bold text-sm">
                                    {index + 1}
                                </div>
                                <div>
                                    <div className="font-medium text-yellow-800 text-sm">
                                        {performer.user.name.split(' ')[0]}
                                    </div>
                                    <div className="text-xs text-yellow-600">
                                        {parseFloat(performer.api).toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}€ API
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* Team Members Grid */}
            <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
                {teamMembers.map((member) => (
                    <TeamMemberCard key={member.id} member={member} onMemberSelect={handleMemberSelect} />
                ))}
            </div>
        </div>
    );
}
