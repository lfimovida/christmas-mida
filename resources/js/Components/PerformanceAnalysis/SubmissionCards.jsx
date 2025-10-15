import { FaUser } from 'react-icons/fa';

export default function SubmissionCards({ selectedMember, teamMembers, auth, userRole, currentAnalysis, currentMonth, currentYear }) {
    // Check if the current user is the supervisor of the selected member
    const isCurrentUserSupervisor = () => {
        if (!auth?.user || !selectedMember) return false;
        
        // If user is JuniorDistrictDirector and viewing a TeamDirector, they are the supervisor
        if (userRole === 'JuniorDistrictDirector' && selectedMember.role_name === 'TeamDirector') {
            return true;
        }
        
        // If user is TeamDirector, they are always the supervisor of their consultants
        if (userRole === 'TeamDirector' && selectedMember.role_name === 'Consultant') {
            return true;
        }
        
        // If user is Coordinator and viewing a JuniorDistrictDirector, they are the supervisor
        if (userRole === 'Coordinator' && selectedMember.role_name === 'JuniorDistrictDirector') {
            return true;
        }
        
        // If user is OperationsDirector and viewing a Coordinator, they are the supervisor
        if (userRole === 'OperationsDirector' && selectedMember.role_name === 'Coordinator') {
            return true;
        }
        
        // If user is CEO and viewing an OperationsDirector, they are the supervisor
        if (userRole === 'CEO' && selectedMember.role_name === 'OperationsDirector') {
            return true;
        }
                
        return false;
    };

    // Find the hierarchical superior
    const hierarchicalSuperior = selectedMember?.supervisor_id
        ? teamMembers.find(member => member.id === selectedMember.supervisor_id)
        : null;

    const renderAvatar = (member) => {
        if (!member) return null;
        
        // Check if backend provides avatar image
        if (member.photo) {
            return (
                <img 
                    src={member.photo} 
                    alt={member.name}
                    className="w-12 h-12 rounded-full object-cover flex-shrink-0"
                />
            );
        }
        
        // Fallback to icon avatar
        return (
            <div className="w-12 h-12 rounded-full bg-orange-500 flex items-center justify-center flex-shrink-0">
                <FaUser className="w-6 h-6 text-white" />
            </div>
        );
    };

    const formatContactInfo = (member) => {
        if (!member) return 'Contacto não disponível';
        
        const phone = member.phone_number;
        const email = member.email || member.contact_email || '';
        
        // Se não tem telefone nem email
        if (!phone && !email) {
            return 'Contacto não disponível';
        }
        
        // Se tem telefone mas não tem email
        if (phone && !email) {
            return phone;
        }
        
        // Se tem email mas não tem telefone
        if (!phone && email) {
            return `${email} (telefone não disponível)`;
        }
        
        // Se tem ambos
        if (phone && email) {
            return `${phone} | ${email}`;
        }
        
        return 'Contacto não disponível';
    };

    const getSubmissionStatus = () => {
        if (!selectedMember) return { title: 'Por submeter', hasSubmitted: false };
        
        // Check if member has submitted performance data
        const hasSubmitted = selectedMember.has_submitted || selectedMember.current_performance || currentAnalysis;
        
        return {
            title: hasSubmitted ? 'Submetido por' : 'Por submeter',
            hasSubmitted: hasSubmitted
        };
    };

    const submissionStatus = getSubmissionStatus();

    return (
        <div className="grid gap-6 grid-cols-1 xl:grid-cols-2">
            {/* First Card - Submitted by Member */}
            <div className={`rounded-2xl p-6 border shadow-sm ${submissionStatus.hasSubmitted ? 'bg-lf-green/5 border-lf-green/20' : 'bg-lf-orange/5 border-lf-orange/20'}`}>
                <div className="flex items-center space-x-5">
                    {renderAvatar(selectedMember)}
                    <div className="flex-1 min-w-0">
                        <div className="flex items-center gap-2 mb-1">
                            <div className={`w-3 h-3 rounded-full ${submissionStatus.hasSubmitted ? 'bg-lf-green' : 'bg-lf-orange'}`}></div>
                            <div className={`text-xs font-medium uppercase tracking-wider text-gray-900 text-semibold`}>
                                {submissionStatus.title}
                            </div>
                        </div>
                        <div className="font-bold text-gray-900 mb-1">
                            {selectedMember?.name || 'Nome não disponível'}
                        </div>
                        <div className="text-xs text-gray-500">
                            {formatContactInfo(selectedMember)}
                        </div>
                    </div>
                </div>
            </div>

            {/* Second Card - Hierarchical Superior */}
            <div className={`rounded-2xl p-6 border shadow-sm ${isCurrentUserSupervisor() ? 'bg-lf-blue/5 border-lf-blue/20' : 'bg-white border-gray-100'}`}>
                <div className="flex items-center space-x-5">
                    {isCurrentUserSupervisor() ? (
                        // Show current user as the supervisor
                        <>
                            {renderAvatar(auth?.user)}
                            <div className="flex-1 min-w-0">
                                <div className="text-xs font-medium text-gray-900 text-semibold uppercase tracking-wider mb-1">
                                    Superior Hierárquico
                                </div>
                                <div className="font-bold text-gray-900 mb-1">
                                    {auth?.user?.name || 'Nome não disponível'} (Eu)
                                </div>
                                <div className="text-xs text-gray-500">
                                    {formatContactInfo(auth?.user)}
                                </div>
                            </div>
                        </>
                    ) : (
                        // Show the hierarchical superior
                        <>
                            {renderAvatar(hierarchicalSuperior)}
                            <div className="flex-1 min-w-0">
                                <div className="text-xs font-medium text-gray-900 text-semibold uppercase tracking-wider mb-1">
                                    Superior Hierárquico
                                </div>
                                <div className="font-bold text-gray-900 mb-1">
                                    {hierarchicalSuperior?.name || 'Nome não disponível'}
                                </div>
                                <div className="text-xs text-gray-500">
                                    {formatContactInfo(hierarchicalSuperior)}
                                </div>
                            </div>
                        </>
                    )}
                </div>
            </div>
        </div>
    );
}
