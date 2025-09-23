export default function TopPerformersList({ topPerformers }) {
    const getInitials = (name) => {
        return name.split(' ').map(word => word[0]).join('').toUpperCase().slice(0, 2);
    };

    const getRankColor = (rank) => {
        switch (rank) {
            case 1: return 'bg-yellow-400 text-white';
            case 2: return 'bg-gray-300 text-gray-800';
            case 3: return 'bg-orange-400 text-white';
            default: return 'bg-gray-200 text-gray-600';
        }
    };

    const getRankIcon = (rank) => {
        switch (rank) {
            case 1: return '🥇';
            case 2: return '🥈';
            case 3: return '🥉';
            default: return rank;
        }
    };

    if (topPerformers.length === 0) {
        return (
            <div className="text-center py-6">
                <div className="w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-3">
                    <svg className="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z" />
                    </svg>
                </div>
                <h4 className="text-lg font-medium text-gray-900 mb-1">Nenhuma performance</h4>
                <p className="text-sm text-gray-500">Ainda não há dados de performance para mostrar.</p>
            </div>
        );
    }

    return (
        <div className="space-y-4">
            <div className="text-center">
                <h3 className="text-lg font-semibold text-gray-900 mb-2">TOP 3</h3>
                <p className="text-sm text-gray-600">Melhores performances da equipa</p>
            </div>

            <div className="space-y-3">
                {topPerformers.map((performer, index) => {
                    const rank = index + 1;
                    return (
                        <div key={performer.id} className="flex items-center space-x-3 p-3 bg-white rounded-lg border border-gray-200 hover:border-blue-300 transition-colors">
                            {/* Rank Badge */}
                            <div className={`w-10 h-10 rounded-full flex items-center justify-center font-bold text-sm ${getRankColor(rank)}`}>
                                {getRankIcon(rank)}
                            </div>

                            {/* Photo/Placeholder */}
                            <div className="flex-shrink-0">
                                {performer.user.photo ? (
                                    <img 
                                        src={performer.user.photo} 
                                        alt={performer.user.name}
                                        className="w-10 h-10 rounded-full object-cover"
                                    />
                                ) : (
                                    <div className="w-10 h-10 bg-blue-500 rounded-full flex items-center justify-center text-white font-bold text-sm">
                                        {getInitials(performer.user.name)}
                                    </div>
                                )}
                            </div>

                            {/* Performance Info */}
                            <div className="flex-grow min-w-0">
                                <div className="font-medium text-gray-900 truncate">
                                    {performer.user.name}
                                </div>
                                <div className="text-sm text-gray-500">
                                    {performer.user.roles?.first()?.display_name || 'N/A'}
                                </div>
                            </div>

                            {/* Performance Score */}
                            <div className="flex-shrink-0 text-right">
                                <div className="text-lg font-bold text-blue-600">
                                    {parseFloat(performer.api).toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}€
                                </div>
                                <div className="text-xs text-gray-500">
                                    {performer.rgpds} RGPDs
                                </div>
                            </div>
                        </div>
                    );
                })}
            </div>

            {/* Performance Legend */}
            <div className="bg-blue-50 rounded-lg p-3 text-center">
                <div className="text-xs text-blue-700">
                    <span className="font-medium">Ranking baseado em:</span> API (€) → RGPDs
                </div>
            </div>
        </div>
    );
}
