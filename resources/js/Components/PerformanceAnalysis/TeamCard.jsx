import { FaUser, FaPlus, FaHome, FaFileAlt, FaUsers } from 'react-icons/fa';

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
                    className="w-20 h-20 rounded-full object-cover mx-auto"
                />
            );
        }

        // Fallback to icon avatar
        return (
            <div className="w-40 h-40 rounded-full bg-lf-blue flex items-center justify-center mx-auto">
                <FaUser className="w-20 h-20 text-white" />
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
                return 'Diretor(a) de Distrito Jr.';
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
            : 0);

    const teamApiValue = member.api_goal !== undefined && member.api_goal !== null
        ? parseFloat(member.api_goal)
        : 0;

    // Calculate Credits/Euro values (using mock data for now)
    const individualCreditsValue = member.individual_credits !== undefined && member.individual_credits !== null
        ? parseFloat(member.individual_credits)
        : 0;

    const teamCreditsValue = member.credits_goal !== undefined && member.credits_goal !== null
        ? parseFloat(member.credits_goal)
        : 0;

    // Check submission status
    const hasNotSubmitted = !member.has_submitted;
    const hasZeroIndividualApi = isNaN(individualApiValue) || individualApiValue === 0;

    const getSubmissionStatus = () => {
        if (hasZeroIndividualApi || hasNotSubmitted) {
            return {
                show: true,
                color: 'bg-lf-orange'
            };
        }
        if (member.has_submitted && !hasZeroIndividualApi) {
            return {
                show: true,
                color: 'bg-success'
            };
        }
        return { show: false };
    };

    const submissionStatus = getSubmissionStatus();

    return (
        <div className="bg-neutral-100 rounded-2xl p-6 relative w-full h-full flex flex-col">
            {/* Status Circle */}
            {submissionStatus.show && (
                <div className="absolute top-4 right-4">
                    <div className={`w-3 h-3 rounded-full ${submissionStatus.color}`}></div>
                </div>
            )}

            {/* Content Area */}
            <div className="flex-1 flex flex-col">
                {/* Name and Role - Fixed height for avatar alignment */}
                <div className="text-center mb-4 h-16 flex flex-col justify-center">
                    <h3 className="text-lg font-extrabold text-lg-black mb-1 leading-tight">
                        {member.name}
                    </h3>
                    <p className="text-sm text-lf-blue font-bold">
                        {getRoleDisplayText()}
                    </p>
                </div>

                {/* Avatar */}
                <div className="mb-6 flex justify-center">
                    {renderAvatar()}
                </div>

                {/* Personal Production */}
                <div className="mb-4 text-center">
                    <h4 className="text-sm sm:text-base font-bold text-lg-black mb-2">Produção Pessoal:</h4>
                    <div className="space-y-1">
                        <div className="flex items-center justify-center gap-2">
                            <FaPlus className="w-3 h-3 text-lf-blue" />
                            <span className="text-sm text-lf-blue">
                                {individualApiValue.toLocaleString('pt-PT')} API
                            </span>
                        </div>
                        <div className="flex items-center justify-center gap-2">
                            <FaHome className="w-3 h-3 text-lf-blue" />
                            <span className="text-sm text-lf-blue">
                                {individualCreditsValue.toLocaleString('pt-PT')} €
                            </span>
                        </div>
                    </div>
                </div>

                {/* Team Production */}
                <div className="mb-6 text-center">
                    <h4 className="text-sm sm:text-base font-bold text-lg-black mb-2">Produção de Equipa:</h4>
                    <div className="space-y-1">
                        <div className="flex items-center justify-center gap-2">
                            <FaPlus className="w-3 h-3 text-lf-blue" />
                            <span className="text-sm text-lf-blue">
                                {teamApiValue.toLocaleString('pt-PT')} API
                            </span>
                        </div>
                        <div className="flex items-center justify-center gap-2">
                            <FaHome className="w-3 h-3 text-lf-blue" />
                            <span className="text-sm text-lf-blue">
                                {teamCreditsValue.toLocaleString('pt-PT')} €
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            {/* Action Buttons - Pushed to bottom */}
            <div className="flex gap-2 mt-auto">
                <button
                    onClick={() => onViewPersonalAnalysis(member.id)}
                    className="flex-1 bg-lf-blue text-white py-2 px-3 rounded-lg text-sm font-medium hover:bg-secondary-hover transition-colors duration-200 flex items-center justify-center gap-1"
                >
                    <FaFileAlt className="w-3 h-3" />
                    <span className="text-xs text-white">Ver análise</span>
                </button>

                {member.role_name !== 'Consultant' && (
                    <button
                        onClick={() => onViewTeam(member.id)}
                        className="flex-1 bg-lf-blue text-white py-2 px-3 rounded-lg text-sm font-medium hover:bg-secondary-hover transition-colors duration-200 flex items-center justify-center gap-1"
                    >
                        <FaUsers className="w-3 h-3" />
                        <span className="text-xs text-white">Ver equipa</span>
                    </button>
                )}
            </div>
        </div>
    );
}
