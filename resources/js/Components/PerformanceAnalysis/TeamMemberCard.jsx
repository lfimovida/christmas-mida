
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
    
    // For directors and district directors, show both individual and total API
    const renderApiDisplay = () => {
        if ((isDirector || isDistrictDirector) && !isNaN(individualApiValue) && !isNaN(apiValue)) {
            const textColor = shouldUseOrangeColor ? 'text-white' : 'text-lf-blue';
            const textColorSecondary = shouldUseOrangeColor ? 'text-white/90' : 'text-lf-blue';
            
            return (
                <div className="space-y-2">
                    <div className={`text-sm md:text-base ${textColorSecondary} font-semibold`}>
                        Individual: {individualApiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API
                    </div>
                    <div className={`text-base md:text-lg ${textColor} font-bold border-t ${shouldUseOrangeColor ? 'border-white/20' : 'border-lf-blue/20'} pt-2`}>
                        Total: {apiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API
                    </div>
                </div>
            );
        }
        
        // Default display for consultants or when individual API is not available
        const displayValue = isNaN(apiValue) ? 'API N/A' : `${apiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API`;
        const textColor = shouldUseOrangeColor ? 'text-white/90' : 'text-lf-blue';
        return (
            <div className={`text-sm md:text-base ${textColor} font-semibold`}>
                {displayValue}
            </div>
        );
    };
    
    // Everyone is always clickable, but opacity-60 if they haven't submitted
    // Exception: JuniorDistrictDirector should not apply opacity to TeamDirector UNLESS they have zero individual API
    // Additional condition: Apply opacity to directors and district directors with individual API = 0
    const isClickable = clickable !== undefined ? clickable : true;
    const hasNotSubmitted = !member.has_submitted;
    const hasZeroIndividualApi = (isDirector || isDistrictDirector) && (isNaN(individualApiValue) || individualApiValue === 0);
    
    // Apply opacity if:
    // 1. Has not submitted (for consultants)
    // 2. Has zero individual API (for directors and district directors, regardless of user role)
    // Exception: Don't apply opacity to TeamDirector for JuniorDistrictDirector UNLESS they have zero individual API
    const shouldApplyOpacity = hasZeroIndividualApi || (hasNotSubmitted && !(userRole === 'JuniorDistrictDirector' && member.role_name === 'TeamDirector'));
    // Apply orange color only for directors on consultants page when user is JuniorDistrictDirector
    const shouldUseOrangeColor = isConsultantsPage && userRole === 'JuniorDistrictDirector';
    const tileBg = shouldUseOrangeColor
        ? 'bg-gradient-to-br bg-lf-orange border border-lf-orange hover:border-lf-orange-light text-white'
        : 'bg-[#C1F2FF] border border-[#C1F2FF] transition-colors duration-200';

    const cardContent = (
        <div className={`p-6 rounded-3xl h-full ${tileBg} transition-colors cursor-pointer ${shouldApplyOpacity ? 'opacity-60' : ''} text-center ${(isDirector || isDistrictDirector) ? 'min-h-[360px]' : ''}`}> 
            <div className="h-full flex flex-col justify-center items-center">
                <div className="mb-6">
                    {renderAvatar()}
                </div>
                <div className="space-y-1">
                    <div className={`text-base md:text-lg font-extrabold ${shouldUseOrangeColor ? 'text-white' : 'text-[#000000]'}`}>
                        {member.name}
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
