export default function TopPerformersList({ topPerformers }) {
    const getInitials = (fullName) => {
        if (!fullName) return '';
        const parts = fullName.trim().split(/\s+/);
        const first = parts[0]?.[0] || '';
        const last = parts.length > 1 ? parts[parts.length - 1][0] : '';
        return `${first}${last}`.toUpperCase();
    };

    if (!topPerformers || topPerformers.length === 0) {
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

    const top3Raw = topPerformers.slice(0, 3);
    // Arrange so #1 is centered, #2 left, #3 right
    const top3 = top3Raw.length === 3
        ? [top3Raw[1], top3Raw[0], top3Raw[2]]
        : top3Raw;

    return (
        <div className="space-y-6">
            <div className="text-center">
                <h3 className="text-lg font-semibold text-gray-900 mb-2">TOP 3</h3>
                <p className="text-sm text-gray-600">Melhores performances da equipa</p>
            </div>

            <div className="grid grid-cols-1 xl:grid-cols-3 gap-6 justify-items-center">
                {top3.map((performer) => {
                    const name = performer.user?.name || '';
                    const initials = getInitials(name);
                    const api = parseFloat(performer.api || 0);
                    return (
                        <div key={performer.id} className="flex flex-col items-center text-center w-40 sm:w-44 md:w-48">
                            <div className="w-24 h-24 rounded-full bg-blue-600 flex items-center justify-center">
                                <span className="text-white font-bold text-xl sm:text-2xl md:text-3xl lg:text-4xl select-none">{initials}</span>
                            </div>
                            <div className="mt-3 text-base font-semibold text-gray-900 w-full truncate">{name}</div>
                            <div className="mt-1 text-sky-500 font-medium text-sm md:text-base">
                                {api.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} API
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
