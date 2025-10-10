import { FaUser } from 'react-icons/fa';

export default function TopPerformersList({ topPerformers, title = "TOP 3", subtitle = "Melhores performances da equipa" }) {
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
    // For desktop: arrange so #1 is centered, #2 left, #3 right
    // For mobile: normal order 1, 2, 3
    let top3;
    if (top3Raw.length === 3) {
        // 3 performers: [#2, #1, #3] = [Left, Center, Right] on desktop, [1, 2, 3] on mobile
        top3 = [top3Raw[1], top3Raw[0], top3Raw[2]];
    } else if (top3Raw.length === 2) {
        // 2 performers: [#2, #1] = [Left, Center] (right empty) on desktop, [1, 2] on mobile
        top3 = [top3Raw[1], top3Raw[0], null];
    } else {
        // 1 performer: [#1] = [Center] (left and right empty) on desktop, [1] on mobile
        top3 = [null, top3Raw[0], null];
    }

    return (
        <div className="space-y-6">
            <div>
                <h3 className="text-xl font-bold text-gray-900 uppercase">{title}</h3>
                <p className="text-sm text-gray-900">{subtitle}</p>
            </div>

            {/* Desktop layout: #1 centered, #2 left, #3 right */}
            <div className="hidden xl:grid grid-cols-3 gap-6 justify-items-center">
                {top3.map((performer, index) => {
                    if (!performer) {
                        // Empty position - show placeholder
                        return (
                        <div key={`empty-${index}`} className="flex flex-col items-center text-center w-40 sm:w-44 md:w-48">
                            <div className="w-36 h-36 rounded-full bg-gray-100 flex items-center justify-center">
                                <FaUser className="text-gray-400 text-5xl" />
                            </div>
                            <div className="mt-3 text-base font-semibold text-gray-400 w-full truncate">-</div>
                            <div className="mt-1 text-gray-400 font-medium text-sm md:text-base">- API</div>
                        </div>
                        );
                    }
                    
                    const name = performer.user?.name || '';
                    const initials = getInitials(name);
                    const api = parseFloat(performer.api || 0);
                    return (
                        <div key={performer.id} className="flex flex-col items-center text-center w-40 sm:w-44 md:w-48">
                            <div className="w-36 h-36 rounded-full bg-[#FE690A] flex items-center justify-center overflow-hidden">
                                {performer.user?.photo ? (
                                    <img 
                                        src={performer.user.photo} 
                                        alt={name}
                                        className="w-full h-full object-cover rounded-full"
                                    />
                                ) : (
                                    <FaUser className="text-white text-5xl" />
                                )}
                            </div>
                            <div className="mt-3 text-base font-semibold text-gray-900 w-full truncate">{name}</div>
                            <div className="mt-1 text-blue-400 font-medium text-sm md:text-base">
                                {api.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} API
                            </div>
                        </div>
                    );
                })}
            </div>

            {/* Mobile layout: normal order 1, 2, 3 */}
            <div className="xl:hidden grid grid-cols-1 gap-6 justify-items-center">
                {top3Raw.map((performer, index) => {
                    const name = performer.user?.name || '';
                    const api = parseFloat(performer.api || 0);
                    return (
                        <div key={performer.id} className="flex flex-col items-center text-center w-40 sm:w-44 md:w-48">
                            <div className="w-36 h-36 rounded-full bg-[#FE690A] flex items-center justify-center overflow-hidden">
                                {performer.user?.photo ? (
                                    <img 
                                        src={performer.user.photo} 
                                        alt={name}
                                        className="w-full h-full object-cover rounded-full"
                                    />
                                ) : (
                                    <FaUser className="text-white text-5xl" />
                                )}
                            </div>
                            <div className="mt-3 text-base font-semibold text-gray-900 w-full truncate">{name}</div>
                            <div className="mt-1 text-blue-400 font-medium text-sm md:text-base">
                                {api.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} API
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
