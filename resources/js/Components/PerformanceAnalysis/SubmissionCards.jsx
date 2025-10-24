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
                    className="w-16 h-16 rounded-full object-cover flex-shrink-0"
                />
            );
        }

        // Fallback to icon avatar
        return (
            <div className="w-20 h-20 rounded-full bg-orange-500 flex items-center justify-center flex-shrink-0">
                <FaUser className="w-10 h-10 text-white" />
            </div>
        );
    };

    const formatSubmissionDate = () => {
        if (!currentAnalysis?.submitted_at) {
            // Try to get submission date from selectedMember if available
            if (selectedMember?.submitted_at) {
                const date = new Date(selectedMember.submitted_at);
                return date.toLocaleDateString('pt-PT', {
                    day: '2-digit',
                    month: '2-digit',
                    year: 'numeric'
                });
            }
            return 'Data de submissão não disponível';
        }

        const date = new Date(currentAnalysis.submitted_at);
        return date.toLocaleDateString('pt-PT', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric'
        });
    };

    const formatPhoneNumber = (member) => {
        if (!member) return null;
        return member.phone_number || null;
    };

    const formatEmail = (member) => {
        if (!member) return null;
        return member.email || member.contact_email || null;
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

    // Check if current user is the direct supervisor
    const isDirectSupervisor = isCurrentUserSupervisor();

    return (
        <div className="grid gap-6 grid-cols-1 xl:grid-cols-2">
            {/* First Card - Submitted by Member */}
            <div className={`rounded-2xl p-6 border shadow-sm ${submissionStatus.hasSubmitted ? 'bg-lf-green/5 border-lf-green/20' : 'bg-lf-orange/5 border-lf-orange/20'}`}>
                <div className="flex items-center space-x-5">
                    <div className="flex-1 min-w-0">
                        {/* Data de submissão */}
                        <div className="text-xs text-lf-black mb-1">
                            {submissionStatus.hasSubmitted ? `Data de submissão: ${formatSubmissionDate()}` : 'Por submeter'}
                        </div>

                        {/* Nome */}
                        <div className="font-bold text-lf-black mb-1 text-lg">
                            {selectedMember?.name || 'Nome não disponível'}
                        </div>

                        {/* Telefone */}
                        {formatPhoneNumber(selectedMember) ? (
                            <div className="text-xs text-lf-black mb-1">
                                {formatPhoneNumber(selectedMember)}
                            </div>
                        ) : (
                            <div className="text-xs text-lf-red mb-1">
                                (telefone não disponível)
                            </div>
                        )}

                        {/* Email */}
                        {formatEmail(selectedMember) && (
                            <div className="text-xs text-lf-black">
                                {formatEmail(selectedMember)}
                            </div>
                        )}
                    </div>

                    {/* Avatar */}
                    {renderAvatar(selectedMember)}
                </div>
            </div>

            {/* Second Card - Hierarchical Superior - Only show if current user is NOT the direct supervisor */}
            {!isDirectSupervisor && (
                <div className="rounded-2xl p-6 border shadow-sm bg-lf-gray border-lf-gray">
                    <div className="flex items-center space-x-5">
                        <div className="flex-1 min-w-0">
                            {/* Título */}
                            <div className="text-xs text-lf-black mb-1">
                                Superior Hierárquico
                            </div>

                            {/* Nome */}
                            <div className="font-bold text-lf-black mb-1 text-lg">
                                {hierarchicalSuperior?.name || 'Nome não disponível'}
                            </div>

                            {/* Telefone */}
                            {formatPhoneNumber(hierarchicalSuperior) ? (
                                <div className="text-xs text-lf-black mb-1">
                                    {formatPhoneNumber(hierarchicalSuperior)}
                                </div>
                            ) : (
                                <div className="text-xs text-lf-red mb-1">
                                    (telefone não disponível)
                                </div>
                            )}

                            {/* Email */}
                            {formatEmail(hierarchicalSuperior) && (
                                <div className="text-xs text-lf-black">
                                    {formatEmail(hierarchicalSuperior)}
                                </div>
                            )}
                        </div>

                        {/* Avatar */}
                        {renderAvatar(hierarchicalSuperior)}
                    </div>
                </div>
            )}
        </div>
    );
}
