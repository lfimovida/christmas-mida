import { useState, useRef, useEffect } from 'react';
import { FaUser } from 'react-icons/fa';

export default function MemberDropdown({
    members = [],
    selectedMember,
    onMemberChange,
    placeholder = "Selecionar membro",
    fullWidth = false
}) {
    const [isOpen, setIsOpen] = useState(false);
    const dropdownRef = useRef(null);

    const handleMemberSelect = (member) => {
        onMemberChange(member.id);
        setIsOpen(false);
    };

    const handleToggle = () => {
        setIsOpen(!isOpen);
    };

    // Close dropdown when clicking outside
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) {
                setIsOpen(false);
            }
        };

        document.addEventListener('mousedown', handleClickOutside);
        return () => {
            document.removeEventListener('mousedown', handleClickOutside);
        };
    }, []);

    const selectedMemberName = selectedMember ? selectedMember.name : placeholder;

    // Get dynamic header based on member roles
    const getHeaderTitle = () => {
        if (members.length === 0) return "Membros da Equipa";

        // Get the most common role among members
        const roleCounts = {};
        members.forEach(member => {
            const role = member.role_name || member.role;
            roleCounts[role] = (roleCounts[role] || 0) + 1;
        });

        const mostCommonRole = Object.keys(roleCounts).reduce((a, b) =>
            roleCounts[a] > roleCounts[b] ? a : b
        );

        // Map role names to display titles
        const roleTitles = {
            'Consultant': 'Consultores',
            'TeamDirector': 'Diretores de Equipa',
            'JuniorDistrictDirector': 'Diretores de Distrito',
            'Coordinator': 'Coordenadores',
            'OperationsDirector': 'Diretores de Operações',
            'CEO': 'CEO'
        };

        return roleTitles[mostCommonRole] || 'Membros da Equipa';
    };

    return (
        <div className="relative" ref={dropdownRef}>
            {/* Member Display Button - Pill Style */}
            <button
                onClick={handleToggle}
                className={`px-4 py-2 bg-primary-light rounded-full text-neutral-900 font-medium text-sm flex items-center gap-2 hover:bg-secondary transition-colors focus:outline-none focus:ring-2 focus:ring-primary focus:ring-opacity-50 ${fullWidth ? 'w-full justify-between' : ''}`}
            >
                <span className="truncate">{selectedMemberName}</span>
                <FaUser className="w-4 h-4 text-accent-ink flex-shrink-0" />
            </button>

            {/* Member Dropdown */}
            {isOpen && (
                <div className="absolute top-full left-0 mt-2 w-full min-w-56 bg-white border border-secondary rounded-2xl shadow-lg z-50 overflow-hidden">
                    <div className="p-4">
                        {/* Header */}
                        <div className="text-center text-base font-bold text-neutral-900 mb-4 border-b border-secondary pb-2">
                            {getHeaderTitle()}
                        </div>

                        {/* Member List */}
                        <div className="space-y-2">
                            {members.map((member) => (
                                <button
                                    key={member.id}
                                    onClick={() => handleMemberSelect(member)}
                                    className={`w-full px-4 py-3 text-sm font-medium rounded-lg transition-all duration-200 text-left flex items-center gap-3 ${
                                        selectedMember?.id === member.id
                                            ? 'bg-primary text-white shadow-sm transform scale-105'
                                            : 'text-neutral-900 hover:bg-primary-light hover:text-neutral-900 hover:shadow-sm'
                                    }`}
                                >
                                    <span className="truncate">{member.name}</span>
                                </button>
                            ))}
                        </div>

                        {/* No Members Message */}
                        {members.length === 0 && (
                            <div className="text-center text-sm text-neutral-900 py-6">
                                <div>Nenhum membro disponível</div>
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
