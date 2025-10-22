import { FaUser } from 'react-icons/fa';

export default function TeamCard({
    member,
    onViewPersonalAnalysis,
    onViewTeam,
    hasSubordinates = false,
    userRole
}) {
    const renderAvatar = () => {
        // Check if backend provides avatar image
        if (member.photo) {
            return (
                <img
                    src={member.photo}
                    alt={member.name}
                    className="w-32 h-32 rounded-full object-cover"
                />
            );
        }

        // Fallback to icon avatar
        return (
            <div className="w-32 h-32 rounded-full bg-[#05a3df] flex items-center justify-center">
                <FaUser className="w-16 h-16 text-lf-light-blue" />
            </div>
        );
    };

    // Function to get role display text
    const getRoleDisplayText = () => {
        switch (member.role_name) {
            case 'Consultant':
                return 'Consultor(a)';
            case 'TeamDirector':
                return 'Diretor(a) de Equipa';
            case 'JuniorDistrictDirector':
                return 'Diretor(a) de Distrito';
            case 'Coordinator':
                return 'Coordenador(a)';
            case 'OperationsDirector':
                return 'Diretor(a) de Operações';
            default:
                return member.role_name || 'Consultor(a)';
        }
    };

    // Calculate API values
    const individualApiValue = member.individual_api !== undefined && member.individual_api !== null
        ? parseFloat(member.individual_api)
        : (member.current_performance?.api !== undefined && member.current_performance?.api !== null
            ? parseFloat(member.current_performance.api)
            : NaN);

    const teamApiValue = member.api_goal !== undefined && member.api_goal !== null
        ? parseFloat(member.api_goal)
        : NaN;

    // Check submission status
    const hasNotSubmitted = !member.has_submitted;
    const hasZeroIndividualApi = isNaN(individualApiValue) || individualApiValue === 0;

    const getSubmissionStatus = () => {
        if (hasZeroIndividualApi || hasNotSubmitted) {
            return {
                show: true,
                text: 'Pendente',
                bgColor: 'bg-lf-orange'
            };
        }
        if (member.has_submitted && !hasZeroIndividualApi) {
            return {
                show: true,
                text: 'Submetido',
                bgColor: 'bg-lf-green'
            };
        }
        return { show: false };
    };

    const submissionStatus = getSubmissionStatus();

    return (
        <div className="bg-white rounded-2xl p-6 shadow-lg border border-gray-200 hover:shadow-xl transition-shadow duration-200 relative">
            {/* Submission Status Indicator */}
            {submissionStatus.show && (
                <div className="absolute top-3 right-3 z-10">
                    <div className={`${submissionStatus.bgColor} text-white text-xs font-bold px-2 py-1 rounded-full shadow-lg`}>
                        {submissionStatus.text}
                    </div>
                </div>
            )}

            <div className="text-center">
                {/* Avatar */}
                <div className="mb-4 flex justify-center">
                    {renderAvatar()}
                </div>

                {/* Name and Role */}
                <h3 className="text-lg font-bold text-gray-900 mb-1">
                    {member.name}
                </h3>
                <p className="text-sm text-lf-blue font-medium mb-4">
                    {getRoleDisplayText()}
                </p>

                {/* API Values */}
                <div className="space-y-2 mb-6">
                    {/* Personal Production */}
                    <div className="bg-gray-50 rounded-lg p-3">
                        <p className="text-xs text-gray-600 mb-1">Produção Pessoal</p>
                        <p className="text-sm font-semibold text-lf-blue">
                            {!isNaN(individualApiValue)
                                ? `${individualApiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API`
                                : 'N/A'
                            }
                        </p>
                    </div>

                    {/* Team Production */}
                    <div className="bg-lf-light-blue/20 rounded-lg p-3">
                        <p className="text-xs text-gray-600 mb-1">Produção da Equipa</p>
                        <p className="text-sm font-bold text-lf-blue">
                            {!isNaN(teamApiValue)
                                ? `${teamApiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API`
                                : 'N/A'
                            }
                        </p>
                    </div>
                </div>

                {/* Action Buttons */}
                <div className="space-y-2">
                    <button
                        onClick={() => onViewPersonalAnalysis(member.id)}
                        className="w-full bg-lf-blue text-white py-2 px-4 rounded-lg font-medium hover:bg-lf-blue-hover transition-colors duration-200"
                    >
                        Ver análise pessoal
                    </button>

                    {hasSubordinates && (
                        <button
                            onClick={() => onViewTeam(member.id)}
                            className="w-full bg-white text-lf-blue border-2 border-lf-blue py-2 px-4 rounded-lg font-medium hover:bg-lf-blue hover:text-white transition-colors duration-200"
                        >
                            Ver equipa
                        </button>
                    )}
                </div>
            </div>
        </div>
    );
}
