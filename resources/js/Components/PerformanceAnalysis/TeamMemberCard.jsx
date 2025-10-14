
import { FaUser } from 'react-icons/fa';

export default function TeamMemberCard({ member, onMemberSelect, clickable, highlightDirector = true, apiOverride }) {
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
    const apiDisplay = isNaN(apiValue)
        ? 'API N/A'
        : `${apiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API`;

    const isDirector = member.role_name === 'TeamDirector' && highlightDirector;
    
    // For consultants: clickable if they have submitted AND have API > 0
    // For directors: clickable if they have submitted
    const defaultClickable = isDirector 
        ? member.has_submitted 
        : member.has_submitted && apiValue > 0;
    
    const isClickable = clickable !== undefined ? clickable : defaultClickable;
    
    const tileBg = isDirector
        ? 'bg-gradient-to-br bg-lf-orange border border-lf-orange hover:border-lf-orange-light text-white'
        : isClickable 
            ? 'bg-[#C1F2FF] border border-[#C1F2FF] transition-colors duration-200'
            : 'bg-[#C1F2FF] border border-[#C1F2FF] transition-colors duration-200';

    const cardContent = (
        <div className={`p-6 rounded-3xl h-full ${tileBg} transition-colors ${isClickable ? 'cursor-pointer' : 'cursor-default'} ${!isClickable && !isDirector ? 'opacity-60' : ''} text-center ${isDirector ? 'min-h-[360px]' : ''}`}> 
            {isDirector ? (
                // Director card: vertically centered layout
                <div className="h-full flex flex-col justify-center items-center">
                    <div className="mb-6">
                        {renderAvatar()}
                    </div>
                    <div className="space-y-1">
                        <div className="text-base md:text-lg font-extrabold text-white">
                            {member.name}
                        </div>
                        <div className="text-sm md:text-base text-white/90 font-semibold">
                            {apiDisplay}
                        </div>
                    </div>
                </div>
            ) : (
                // Consultant card: vertically centered layout
                <div className="h-full flex flex-col justify-center items-center">
                    <div className="mb-6">
                        {renderAvatar()}
                    </div>
                    <div className="space-y-1">
                        <div className="text-base md:text-lg font-extrabold text-[#000000]">
                            {member.name}
                        </div>
                        <div className="text-sm md:text-base text-lf-blue font-semibold">
                            {apiDisplay}
                        </div>
                    </div>
                </div>
            )}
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
