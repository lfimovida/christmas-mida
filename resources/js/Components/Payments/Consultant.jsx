import { useState, useEffect } from "react";
import SearchInput from "./SearchInput";
import ConsultantCommissionList from "./ConsultantCommissionList";
import { X } from "lucide-react";
import UserAvatar from "../UserAvatar";
import { useSessionFilter } from "@/Utils/useSessionFilter";

export default function PaymentsConsultant({ resultados = { groups: {} } }) {
    const [selectedGroup, setSelectedGroup] = useState('internos');
    // LF-279 — a pesquisa mantém-se até o browser fechar.
    const [searchQuery, setSearchQuery] = useSessionFilter('search', '');
    const [selectedUser, setSelectedUser] = useState(null);

    // Set default selected group based on available groups
    useEffect(() => {
        const availableGroups = Object.keys(resultados?.groups || {});
        if (availableGroups.length > 0) {
            // If 'internos' is available, use it; otherwise use the first available group
            const defaultGroup = availableGroups.includes('internos') 
                ? 'internos' 
                : availableGroups[0];
            setSelectedGroup(defaultGroup);
        }
    }, [resultados]);

    const groupLabels = {
        'internos': 'INTERNOS',
        'c': 'C',
        'consultant': 'CONSULTORES',
        'de': 'DE',
        'ddj': 'DDJ',
        'cn': 'CN',
        'do': 'DO',
        'da': 'DA',
        'df': 'DF',
        'ceo': 'CEO',
        'md': 'MD',
        'ad': 'AD',
        'cm': 'CM',
        'nc': 'NC',
        'sc': 'SC',
        'inactive': 'INATIVOS'
    };

    // Get users for selected group
    const users = resultados?.groups?.[selectedGroup] || [];
    
    // Filter users by search query
    const filteredUsers = users.filter(user => {
        if (!searchQuery) return true;
        const query = searchQuery.toLowerCase();
        return (
            user.name?.toLowerCase().includes(query) ||
            user.email?.toLowerCase().includes(query) ||
            user.role?.toLowerCase().includes(query)
        );
    });

    // If user is selected, show their commissions
    if (selectedUser) {
        return (
            <div className="space-y-4">
                <div className="flex items-center justify-between">
                    <button
                        onClick={() => setSelectedUser(null)}
                        className="flex items-center gap-2 text-primary hover:text-accent-ink"
                    >
                        <X size={20} />
                        <span>Voltar</span>
                    </button>
                </div>
                <ConsultantCommissionList
                    userId={selectedUser.id}
                    userName={selectedUser.name}
                />
            </div>
        );
    }

    return (
        <div className="px-4 sm:px-6 md:px-0"> 
            <div className="w-full sm:w-1/2 md:w-4/12 relative mb-4 sm:mb-6">
                <SearchInput 
                    placeholder={'Procure uma pessoa ou número interno'}
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                />
            </div>
            
            <p className="text-accent-ink mb-2 sm:mb-4 text-xs sm:text-sm">SELECIONAR</p>
            <p className="text-primary font-bold text-2xl sm:text-4xl md:text-5xl lg:text-6xl mb-4 sm:mb-6">
                GRUPO
            </p>
            
            <div className="flex flex-wrap gap-2 sm:gap-3 md:gap-4 mb-6 sm:mb-8">
                {Object.entries(groupLabels)
                    .filter(([key]) => resultados?.groups?.[key] !== undefined)
                    .map(([key, label]) => (
                        <button
                            key={key}
                            onClick={() => setSelectedGroup(key)}
                            className={`px-3 py-2 sm:px-4 sm:py-2 md:px-6 md:py-3 cursor-pointer font-bold text-sm sm:text-base md:text-lg rounded-2xl sm:rounded-full border-2 transition-all duration-300 ${
                                selectedGroup === key
                                    ? 'text-accent-foreground bg-accent border-accent shadow-lg scale-105'
                                    : 'text-primary bg-white border-neutral-200 hover:border-accent hover:bg-accent/10 hover:scale-105'
                            }`}
                        >
                            {label}
                        </button>
                    ))}
            </div>
            
            <p className="text-accent-ink mb-2 sm:mb-4 text-xs sm:text-sm">SELECIONAR PESSOAS DE</p>
            <p className="text-primary font-bold text-2xl sm:text-4xl md:text-5xl lg:text-6xl mb-4 sm:mb-6">
                {groupLabels[selectedGroup]}
            </p>
            
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                {filteredUsers.length > 0 ? (
                    filteredUsers.map((user) => (
                        <div 
                            key={user.id} 
                            className="cursor-pointer"
                            onClick={() => setSelectedUser(user)}
                        >
                            <div className="bg-white p-3 sm:p-4 rounded-lg pl-16 sm:pl-20 relative hover:shadow-lg transition-shadow">
                                <div className="absolute left-3 sm:left-4">
                                    <UserAvatar
                                        photo={user.photo}
                                        name={user.name}
                                        size="sm"
                                        className="border-2 border-primary"
                                    />
                                </div>
                                <b className="text-sm sm:text-base block mb-1">{user.name || 'N/A'}</b>
                                <span className="text-xs sm:text-sm text-neutral-700">{user.role || 'N/A'}</span>
                            </div>
                        </div>
                    ))
                ) : (
                    <div className="col-span-1 sm:col-span-2 lg:col-span-3 text-center text-neutral-600 py-8">
                        {searchQuery ? 'Nenhum resultado encontrado' : 'Nenhum utilizador encontrado neste grupo'}
                    </div>
                )}
            </div>
        </div>
    );
}
