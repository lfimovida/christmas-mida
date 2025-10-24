import { FaUser, FaCalendarAlt, FaExclamationTriangle, FaPlus, FaHome } from 'react-icons/fa';

export default function TopPerformersList({ topPerformers, title = "TOP 3", subtitle = "Melhores performances da equipa", currentMonth, currentYear, reference = null }) {
    // Function to get month name in Portuguese
    const getMonthName = (month) => {
        const months = [
            'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
            'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'
        ];
        return months[month - 1] || '';
    };

    // Filter out users who haven't submitted their analysis (api = 0 or null/undefined)
    const validPerformers = topPerformers?.filter(performer => {
        const api = parseFloat(performer.api || 0);
        return api > 0;
    }) || [];

    // Always show title and subtitle
    const renderTitle = () => (
        <div>
            <h3 className="text-xl font-bold text-gray-900 uppercase">{title}</h3>
        </div>
    );

    if (!topPerformers || topPerformers.length === 0 || validPerformers.length === 0) {
        const monthName = currentMonth ? getMonthName(currentMonth) : '';
        const periodText = currentMonth && currentYear ? `${monthName} de ${currentYear}` : 'período selecionado';

        return (
            <div className="lg:space-y-6">
                {renderTitle()}
                <div className="text-center py-8">
                    <div className="w-20 h-20 bg-lf-orange/10 rounded-full flex items-center justify-center mx-auto mb-4">
                        <FaExclamationTriangle className="w-10 h-10 text-lf-orange" />
                    </div>
                    <h4 className="text-lg font-semibold text-gray-900 mb-2">Nenhuma performance registada</h4>
                    <div className="flex items-center justify-center gap-2 mb-3">
                        <FaCalendarAlt className="w-4 h-4 text-gray-400" />
                        <p className="text-sm text-gray-600">
                            Para <span className="font-medium text-gray-800">{periodText}</span>
                        </p>
                    </div>
                </div>
            </div>
        );
    }

    const top3Raw = validPerformers.slice(0, 3);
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
        <div className="lg:space-y-6">
            {renderTitle()}

            {/* Desktop layout: #1 centered, #2 left, #3 right */}
            <div className="hidden xl:grid grid-cols-3 gap-6 justify-items-center">
                {top3.map((performer, index) => {
                    if (!performer) {
                        // Empty position - show nothing
                        return null;
                    }

                    const name = performer.user?.name || '';
                    const api = parseFloat(performer.api || 0);
                    const individualCreditsValue = parseFloat(performer.individualCreditsValue || 0);
                    return (
                        <div key={performer.id} className="flex flex-col items-center text-center w-40 sm:w-44 md:w-48">
                            <div className="w-36 h-36 rounded-full bg-lf-orange flex items-center justify-center overflow-hidden">
                                {performer.user?.photo ? (
                                    <img
                                        src={performer.user.photo}
                                        alt={name}
                                        className="w-full h-full object-cover rounded-full"
                                    />
                                ) : (
                                    <FaUser className="text-white text-6xl" />
                                )}
                            </div>
                            <div className="mt-3 text-base font-bold text-gray-900 w-full truncate">{name}</div>
                            <div className="mt-1 flex items-center justify-center gap-1 text-lf-blue font-medium text-sm md:text-base">
                                <FaPlus className="w-3 h-3" />
                                <span>{api.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} API</span>
                            </div>
                            <div className="mt-1 flex items-center justify-center gap-1 text-lf-blue font-medium text-sm md:text-base">
                                <FaHome className="w-3 h-3" />
                                <span>{individualCreditsValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} €</span>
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
                    const individualCreditsValue = parseFloat(performer.individualCreditsValue || 0);
                    return (
                        <div key={performer.id} className="flex flex-col items-center text-center w-40 sm:w-44 md:w-48">
                            <div className="w-36 h-36 rounded-full bg-lf-orange flex items-center justify-center overflow-hidden">
                                {performer.user?.photo ? (
                                    <img
                                        src={performer.user.photo}
                                        alt={name}
                                        className="w-full h-full object-cover rounded-full"
                                    />
                                ) : (
                                    <FaUser className="text-white text-6xl" />
                                )}
                            </div>
                            <div className="mt-3 text-base font-bold text-gray-900 w-full truncate">{name}</div>
                            <div className="mt-1 flex items-center justify-center gap-1 text-lf-blue font-medium text-sm md:text-base">
                                <FaPlus className="w-3 h-3" />
                                <span>{api.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} API</span>
                            </div>
                            <div className="mt-1 flex items-center justify-center gap-1 text-lf-blue font-medium text-sm md:text-base">
                                <FaHome className="w-3 h-3" />
                                <span>{individualCreditsValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 0 })} €</span>
                            </div>
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
