
import { FaUser } from 'react-icons/fa';

export default function TeamMemberCard({ member, onMemberSelect, clickable, highlightDirector = true, apiOverride, individualApi, userRole, isConsultantsPage = false }) {
    const renderAvatar = () => {
        // Check if backend provides avatar image
        if (member.photo) {
            return (
                <img
                    src={member.photo}
                    alt={member.name}
                    className="w-40 h-40 rounded-full object-cover"
                />
            );
        }

        // Fallback to icon avatar
        return (
            <div className="w-40 h-40 rounded-full bg-[#05a3df] flex items-center justify-center">
                <FaUser className="w-20 h-20 text-lf-light-blue" />
            </div>
        );
    };


    const apiValue = apiOverride !== undefined && apiOverride !== null
        ? parseFloat(apiOverride)
        : (member.api_goal !== undefined && member.api_goal !== null ? parseFloat(member.api_goal) : NaN);

    const individualApiValue = individualApi !== undefined && individualApi !== null
        ? parseFloat(individualApi)
        : (member.current_performance?.api !== undefined && member.current_performance?.api !== null ? parseFloat(member.current_performance.api) : NaN);

    const isDirector = member.role_name === 'TeamDirector' && highlightDirector;
    const isDistrictDirector = member.role_name === 'JuniorDistrictDirector';
    const isCoordinator = member.role_name === 'Coordinator';
    const isOperationsDirector = member.role_name === 'OperationsDirector';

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

    // For directors, district directors, coordinators, and operations directors, show both individual and total API
    const renderApiDisplay = () => {
        if ((isDirector || isDistrictDirector || isCoordinator || isOperationsDirector) && !isNaN(individualApiValue) && !isNaN(apiValue)) {
            return (
                <div className="space-y-2">
                    <div className={`text-sm md:text-base text-lf-blue font-semibold`}>
                        Pessoal: {individualApiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API
                    </div>
                    <div className={`text-sm md:text-base text-lf-blue font-bold border-t border-lf-blue/20 pt-2`}>
                        Total: {apiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API
                    </div>
                </div>
            );
        }

        // Default display for consultants or when individual API is not available
        const displayValue = isNaN(apiValue) ? 'API N/A' : `${apiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API`;
        return (
            <div className={`text-sm md:text-base text-lf-blue font-semibold`}>
                {displayValue}
            </div>
        );
    };

    // Check if member hasn't submitted their performance analysis
    const isClickable = clickable !== undefined ? clickable : true;
    const hasNotSubmitted = !member.has_submitted;
    const hasZeroIndividualApi = (isDirector || isDistrictDirector) && (isNaN(individualApiValue) || individualApiValue === 0);

    // Determine submission status and create appropriate indicator
    const getSubmissionStatus = () => {
        if (hasZeroIndividualApi || (hasNotSubmitted && !(userRole === 'JuniorDistrictDirector' && member.role_name === 'TeamDirector'))) {
            return {
                show: true,
                text: 'Pendente',
                bgColor: 'bg-lf-orange'
            };
        }
        // Check if member has submitted (opposite of hasNotSubmitted)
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
    const tileBg = 'bg-[#C1F2FF] border border-[#C1F2FF] transition-colors duration-200';

    const cardContent = (
        <div className={`p-6 rounded-3xl h-full ${tileBg} transition-colors cursor-pointer text-center ${(isDirector || isDistrictDirector) ? 'min-h-[360px]' : ''} relative`}>

            {/* Submission Status Indicator */}
            {submissionStatus.show && (
                <div className="absolute top-3 right-3 z-10">
                    <div className={`${submissionStatus.bgColor} text-white text-xs font-bold px-2 py-1 rounded-full shadow-lg`}>
                        {submissionStatus.text}
                    </div>
                </div>
            )}

            <div className="h-full flex flex-col justify-center items-center">
                <div className="mb-6">
                    {renderAvatar()}
                </div>
                <div className="space-y-1">
                    <div className={`text-base md:text-lg font-extrabold text-[#000000]`}>
                        {member.name}
                    </div>
                    <div className={`text-sm text-lf-blue font-medium`}>
                        {getRoleDisplayText()}
                    </div>
                    {renderApiDisplay()}
                </div>
            </div>
        </div>
    );

    return isClickable ? (
        <div onClick={() => onMemberSelect && onMemberSelect(member.id)}>
            {cardContent}
        </div>
    ) : (
        cardContent
    );
}
