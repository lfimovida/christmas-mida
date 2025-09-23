export default function TeamObjectivesGauge({ teamObjectives, monthlyComparison }) {
    const formatNumber = (num) => {
        if (num >= 1000000) {
            return (num / 1000000).toFixed(1) + 'M';
        } else if (num >= 1000) {
            return (num / 1000).toFixed(1) + 'K';
        }
        return num.toString();
    };

    const getVarianceColor = (variance) => {
        if (variance > 0) return 'text-green-600';
        if (variance < 0) return 'text-red-600';
        return 'text-gray-600';
    };

    const getVarianceIcon = (variance) => {
        if (variance > 0) return '↗';
        if (variance < 0) return '↘';
        return '→';
    };

    return (
        <div className="space-y-6">
            {/* Team Objectives Title */}
            <div className="text-center">
                <h3 className="text-lg font-semibold text-gray-900">Objetivos totais</h3>
                <p className="text-sm text-gray-600">Performance da equipa este mês</p>
            </div>

            {/* API Total */}
            <div className="text-center">
                <div className="text-3xl font-bold text-blue-600 mb-2">
                    {parseFloat(teamObjectives.api).toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}€
                </div>
                <div className="text-sm text-gray-600 mb-1">API Total</div>
                <div className={`text-sm flex items-center justify-center ${getVarianceColor(monthlyComparison.api_variance)}`}>
                    <span className="mr-1">{getVarianceIcon(monthlyComparison.api_variance)}</span>
                    {monthlyComparison.api_variance !== 0 ? `${monthlyComparison.api_variance > 0 ? '+' : ''}${monthlyComparison.api_variance.toFixed(1)}%` : 'Sem variação'}
                </div>
            </div>

            {/* RGPDs Total */}
            <div className="text-center">
                <div className="text-3xl font-bold text-green-600 mb-2">
                    {teamObjectives.rgpds}
                </div>
                <div className="text-sm text-gray-600 mb-1">RGPDs Total</div>
                <div className={`text-sm flex items-center justify-center ${getVarianceColor(monthlyComparison.rgpds_variance)}`}>
                    <span className="mr-1">{getVarianceIcon(monthlyComparison.rgpds_variance)}</span>
                    {monthlyComparison.rgpds_variance !== 0 ? `${monthlyComparison.rgpds_variance > 0 ? '+' : ''}${monthlyComparison.rgpds_variance.toFixed(1)}%` : 'Sem variação'}
                </div>
            </div>

            {/* Team Stats */}
            <div className="bg-gray-50 rounded-lg p-4 text-center">
                <div className="text-sm text-gray-600 mb-1">Membros da equipa</div>
                <div className="text-2xl font-bold text-gray-900">{teamObjectives.member_count}</div>
                <div className="text-xs text-gray-500">
                    {teamObjectives.submitted_count} com análise submetida
                </div>
            </div>
        </div>
    );
}
