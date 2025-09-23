
export default function TeamMemberCard({ member, onMemberSelect }) {
    const getInitials = (name) => {
        return name.split(' ').map(word => word[0]).join('').toUpperCase().slice(0, 2);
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

    const cardContent = (
        <div className={`block p-4 rounded-lg border-2 hover:border-blue-400 transition-colors cursor-pointer ${statusDisplay.bgColor} ${statusDisplay.borderColor}`}>
            <div className="flex items-center space-x-4">
                {/* Photo/Placeholder */}
                <div className="flex-shrink-0">
                    {member.photo ? (
                        <img 
                            src={member.photo} 
                            alt={member.name}
                            className="w-12 h-12 rounded-full object-cover"
                        />
                    ) : (
                        <div className="w-12 h-12 bg-blue-500 rounded-full flex items-center justify-center text-white font-bold text-lg">
                            {getInitials(member.name)}
                        </div>
                    )}
                </div>

                {/* Member Info */}
                <div className="flex-grow min-w-0">
                    <h3 className="text-lg font-semibold text-gray-900 truncate">
                        {member.name}
                    </h3>
                    <p className="text-sm text-gray-500 truncate">
                        {member.role}
                    </p>
                    
                    {/* Performance Goals */}
                    <div className="mt-2 space-y-1 text-sm">
                        <div className="flex items-center">
                            <span className="text-gray-500 mr-1">API:</span>
                            <span className="font-semibold text-blue-600">
                                {member.api_goal ? `${parseFloat(member.api_goal).toLocaleString('pt-PT', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}€` : 'N/A'}
                            </span>
                        </div>
                        <div className="flex items-center">
                            <span className="text-gray-500 mr-1">RGPDs:</span>
                            <span className="font-semibold text-green-600">
                                {member.rgpds_goal || 'N/A'}
                            </span>
                        </div>
                    </div>
                </div>

                {/* Status Icon */}
                <div className="flex-shrink-0">
                    {statusDisplay.icon}
                </div>
            </div>
        </div>
    );

    return member.has_submitted ? (
        <div onClick={() => onMemberSelect(member.id)}>
            {cardContent}
        </div>
    ) : (
        cardContent
    );
}
