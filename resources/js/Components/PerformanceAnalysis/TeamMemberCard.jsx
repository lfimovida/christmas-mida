
import { FaUser } from 'react-icons/fa';

export default function TeamMemberCard({ member, onMemberSelect, clickable, variant = 'tile', highlightDirector = true, apiOverride }) {
    const renderAvatar = () => {
        // Check if backend provides avatar image
        if (member.avatar_img) {
            return (
                <img 
                    src={member.avatar_img} 
                    alt={member.name}
                    className="w-40 h-40 rounded-full object-cover"
                />
            );
        }
        
        // Fallback to icon avatar
        return (
            <div className="w-40 h-40 rounded-full bg-[#05a3df] flex items-center justify-center">
                <FaUser className="w-20 h-20" style={{ color: '#C1F2FF' }} />
            </div>
        );
    };

    const getStatusDisplay = (hasSubmitted) => {
        if (hasSubmitted) {
            return {
                icon: (
                    <svg className="w-5 h-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
                    </svg>
                ),
                bgColor: 'bg-blue-50',
                borderColor: 'border-blue-200'
            };
        } else {
            return {
                icon: (
                    <svg className="w-5 h-5 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                ),
                bgColor: 'bg-yellow-50',
                borderColor: 'border-yellow-200'
            };
        }
    };

    const statusDisplay = getStatusDisplay(member.has_submitted);

    const apiValue = apiOverride !== undefined && apiOverride !== null
        ? parseFloat(apiOverride)
        : (member.api_goal !== undefined && member.api_goal !== null ? parseFloat(member.api_goal) : NaN);
    const apiDisplay = isNaN(apiValue)
        ? 'API N/A'
        : `${apiValue.toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })} API`;

    const isDirector = member.role_name === 'TeamDirector' && highlightDirector;
    const defaultClickable = member.has_submitted;
    const isClickable = clickable !== undefined ? clickable : defaultClickable;
    
    const tileBg = isDirector
        ? 'bg-gradient-to-br bg-lf-orange border border-lf-orange hover:border-lf-orange-light text-white'
        : isClickable 
            ? 'bg-[#C1F2FF] border border-[#C1F2FF] hover:bg-[#2EC8FF] hover:border-[#2EC8FF] transition-colors duration-200'
            : 'bg-[#C1F2FF] border border-[#C1F2FF] transition-colors duration-200';
    const avatarBg = isDirector ? 'bg-white/20' : 'bg-blue-500/90';

    const cardContent = (
        variant === 'tile' ? (
            <div className={`p-6 rounded-3xl h-full ${tileBg} transition-colors ${isClickable ? 'cursor-pointer' : 'cursor-default'} ${!isClickable && !isDirector ? 'opacity-60' : ''} text-center ${isDirector ? 'min-h-[360px]' : ''}`}> 
                <div className="mx-auto mb-5 flex justify-center">
                    {renderAvatar()}
                </div>
                <div className="space-y-1">
                    <div className={`text-base md:text-lg font-extrabold ${isDirector ? 'text-white' : 'text-[#000000]'}`}>
                        {member.name}
                    </div>
                    <div className={`text-sm md:text-base ${isDirector ? 'text-white/90' : 'text-[#00A4DF]'} font-semibold`}>
                        {apiDisplay}
                    </div>
                </div>
            </div>
        ) : (
            <div className={`block p-4 rounded-lg border-2 hover:border-blue-400 transition-colors cursor-pointer ${statusDisplay.bgColor} ${statusDisplay.borderColor}`}>
                <div className="flex items-center space-x-4">
                    <div className="flex-shrink-0">
                        {member.avatar_img ? (
                            <img 
                                src={member.avatar_img} 
                                alt={member.name}
                                className="w-12 h-12 rounded-full object-cover"
                            />
                        ) : (
                            <div className="w-12 h-12 bg-blue-500 rounded-full flex items-center justify-center">
                                <FaUser className="w-6 h-6" style={{ color: '#C1F2FF' }} />
                            </div>
                        )}
                    </div>
                    <div className="flex-grow min-w-0">
                        <h3 className="text-lg font-semibold text-gray-900 truncate">{member.name}</h3>
                        <p className="text-sm text-gray-500 truncate">{member.role}</p>
                        <div className="mt-2 space-y-1 text-sm">
                            <div className="flex items-center">
                                <span className="text-gray-500 mr-1">API:</span>
                                <span className="font-semibold text-blue-600">{apiDisplay}</span>
                            </div>
                            <div className="flex items-center">
                                <span className="text-gray-500 mr-1">RGPDs:</span>
                                <span className="font-semibold text-green-600">{member.rgpds_goal || 'N/A'}</span>
                            </div>
                        </div>
                    </div>
                    <div className="flex-shrink-0">
                        {statusDisplay.icon}
                    </div>
                </div>
            </div>
        )
    );

    return isClickable ? (
        <div onClick={() => onMemberSelect && onMemberSelect(member.id)}>
            {cardContent}
        </div>
    ) : (
        cardContent
    );
}
