import React, { useState } from "react";
import Avatar, { genConfig } from "react-nice-avatar";

export default function RankingTeam({ itens = [] }) {
    const [expandedUser, setExpandedUser] = useState(null);

    const toggleUser = (userId) => {
        setExpandedUser(expandedUser === userId ? null : userId);
    };

    return (
        <div className="flex flex-col gap-3 sm:gap-4">
            {itens.map((item, index) => {
                const isExpanded = expandedUser === item.id;
                return (
                    <div key={item.id || index} className="border border-gray-200 rounded-lg p-3 sm:p-4">
                        <div 
                            className="flex items-center gap-2 sm:gap-3 md:gap-4 min-w-0 cursor-pointer"
                            onClick={() => toggleUser(item.id)}
                        >
                            <div className="flex-shrink-0">
                                {item.avatar ? (
                                    <img 
                                        src={item.avatar} 
                                        alt={item.name}
                                        className="w-10 h-10 sm:w-12 sm:h-12 md:w-14 md:h-14 rounded-full object-cover"
                                    />
                                ) : (
                                    <Avatar className="w-10 h-10 sm:w-12 sm:h-12 md:w-14 md:h-14" {...genConfig(item.name)} />
                                )}
                            </div>
                            <div className="flex-1 min-w-0 flex flex-col sm:flex-row sm:items-center gap-1 sm:gap-2 md:gap-3 overflow-hidden">
                                <div className="text-primary text-xs sm:text-sm font-bold truncate min-w-0">{item.name}</div>
                                {item.email && (
                                    <div className="text-lf-light-blue text-xs sm:text-sm truncate min-w-0 break-all sm:break-normal">{item.email}</div>
                                )}
                            </div>
                            <div className="flex-shrink-0 text-primary text-xs sm:text-sm font-bold whitespace-nowrap">
                                {item.value?.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} API
                            </div>
                            <div className="flex-shrink-0 text-primary">
                                {isExpanded ? '▼' : '▶'}
                            </div>
                        </div>
                        
                        {isExpanded && (
                            <div className="mt-3 pt-3 border-t border-gray-200 grid grid-cols-2 gap-3 sm:gap-4">
                                <div className="bg-lf-light-blue rounded-lg p-2 sm:p-3">
                                    <div className="text-xs text-gray-600 mb-1">Apólices Aprovadas</div>
                                    <div className="text-lg sm:text-xl font-bold text-primary">{item.policies_approved ?? 0}</div>
                                </div>
                                <div className="bg-lf-light-blue rounded-lg p-2 sm:p-3">
                                    <div className="text-xs text-gray-600 mb-1">Apólices Canceladas</div>
                                    <div className="text-lg sm:text-xl font-bold text-primary">{item.policies_cancelled ?? 0}</div>
                                </div>
                                <div className="bg-lf-light-blue rounded-lg p-2 sm:p-3">
                                    <div className="text-xs text-gray-600 mb-1">Propostas Negadas</div>
                                    <div className="text-lg sm:text-xl font-bold text-primary">{item.proposals_denied ?? 0}</div>
                                </div>
                                <div className="bg-lf-light-blue rounded-lg p-2 sm:p-3">
                                    <div className="text-xs text-gray-600 mb-1">Propostas Pendentes</div>
                                    <div className="text-lg sm:text-xl font-bold text-primary">{item.proposals_pending ?? 0}</div>
                                </div>
                                <div className="bg-lf-light-blue rounded-lg p-2 sm:p-3 col-span-2">
                                    <div className="text-xs text-gray-600 mb-1">Total Financiamentos</div>
                                    <div className="text-lg sm:text-xl font-bold text-primary">
                                        {item.fundings_total?.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) ?? '0,00'}€
                                    </div>
                                </div>
                            </div>
                        )}
                    </div>
                )
            })}
        </div>
    );
}
