import { useState } from "react";
import SearchInput from "./SearchInput";
import SalaryPaymentList from "./SalaryPaymentList";
import { X } from "lucide-react";

export default function PaymentsInternal({ internos = [] }) {
    const [searchQuery, setSearchQuery] = useState('');
    const [selectedUser, setSelectedUser] = useState(null);
    
    // Filter users by search query
    const filteredUsers = internos.filter(user => {
        if (!searchQuery) return true;
        const query = searchQuery.toLowerCase();
        return (
            user.name?.toLowerCase().includes(query) ||
            user.email?.toLowerCase().includes(query) ||
            user.role?.toLowerCase().includes(query)
        );
    });

    // If user is selected, show their salary payments
    if (selectedUser) {
        return (
            <div className="space-y-4">
                <div className="flex items-center justify-between">
                    <button
                        onClick={() => setSelectedUser(null)}
                        className="flex items-center gap-2 text-primary hover:text-accent"
                    >
                        <X size={20} />
                        <span>Voltar</span>
                    </button>
                </div>
                <SalaryPaymentList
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
            
            <p className="text-accent mb-2 sm:mb-4 text-xs sm:text-sm">SELECIONAR</p>
            <p className="text-primary font-bold text-2xl sm:text-4xl md:text-5xl lg:text-6xl mb-4 sm:mb-6">
                INTERNOS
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
                                {user.photo ? (
                                    <img
                                        src={`/storage/${user.photo}`}
                                        alt={user.name}
                                        className="w-12 h-12 sm:w-14 sm:h-14 rounded-full object-cover absolute left-3 sm:left-4 border-2 border-primary"
                                    />
                                ) : (
                                    <img
                                        src="img/default-avatar.png"
                                        alt={user.name}
                                        className="w-12 h-12 sm:w-14 sm:h-14 rounded-full object-cover absolute left-3 sm:left-4 border-2 border-primary"
                                    />
                                )}
                                <b className="text-sm sm:text-base block mb-1">{user.name || 'N/A'}</b>
                                <span className="text-xs sm:text-sm text-gray-600">{user.role || 'N/A'}</span>
                            </div>
                        </div>
                    ))
                ) : (
                    <div className="col-span-1 sm:col-span-2 lg:col-span-3 text-center text-gray-500 py-8">
                        {searchQuery ? 'Nenhum resultado encontrado' : 'Nenhum interno encontrado'}
                    </div>
                )}
            </div>
        </div>
    );
}
