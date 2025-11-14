import { useState } from "react";
import SearchInput from "./SearchInput";
import { FaCaretDown } from "react-icons/fa";

export default function PaymentsConsultant({ resultados }) {
    const [selectedGroup, setSelectedGroup] = useState('internos');
    const [searchQuery, setSearchQuery] = useState('');

    const groupLabels = {
        'internos': 'INTERNOS',
        'c': 'C',
        'de': 'DE',
        'ddj': 'DDJ',
        'cn': 'CN',
        'do': 'DO',
        'da': 'DA',
        'df': 'DF'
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

    return (
        <> 
            <div className="w-4/12 relative">
                <SearchInput 
                    placeholder={'Procure uma pessoa ou número interno'}
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                />
            </div>
            <br/>
            <p className="text-lf-orange mb-4">SELECIONAR</p>
            <p className="text-lf-blue font-bold text-6xl flex">
                <b>GRUPO</b>
            </p>
            <br/>
            <p>
                {Object.entries(groupLabels).map(([key, label]) => (
                    <b
                        key={key}
                        onClick={() => setSelectedGroup(key)}
                        className={`p-4 cursor-pointer font-bold text-lg rounded-lg mr-4 ${
                            selectedGroup === key
                                ? 'text-white bg-lf-orange'
                                : 'text-lf-blue bg-white'
                        }`}
                    >
                        {label}
                    </b>
                ))}
            </p>
            <br/>
            <br/>
            <p className="text-lf-orange mb-4">SELECIONAR PESSOAS DE</p>
            <p className="text-lf-blue font-bold text-6xl flex">
                <b>{groupLabels[selectedGroup]}</b>
            </p>
            <br/>
            <div className="grid grid-cols-3">
                {filteredUsers.length > 0 ? (
                    filteredUsers.map((user) => (
                        <div key={user.id} className="pr-4 pb-4">
                            <div className="bg-white p-4 rounded-lg pl-20 relative">
                                {user.photo ? (
                                    <img
                                        src={user.photo}
                                        alt={user.name}
                                        className="bg-lf-orange rounded-full p-6 absolute left-4 w-14 h-14 object-cover"
                                    />
                                ) : (
                                    <div className="bg-lf-orange rounded-full p-6 absolute left-4"></div>
                                )}
                                <b>{user.name || 'N/A'}</b><br/>
                                {user.role || 'N/A'}
                            </div>
                        </div>
                    ))
                ) : (
                    <div className="col-span-3 text-center text-gray-500 py-8">
                        {searchQuery ? 'Nenhum resultado encontrado' : 'Nenhum usuário encontrado neste grupo'}
                    </div>
                )}
            </div>
        </>
    );
}
