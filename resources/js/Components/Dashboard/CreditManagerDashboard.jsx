import NavButton from "@/Components/Dashboard/NavButton";
import { Bar } from "react-chartjs-2";
import {
    Chart as ChartJS,
    CategoryScale,
    LinearScale,
    BarElement,
    Tooltip,
    Legend,
} from "chart.js";
import RankingTeam from "@/Components/Dashboard/RankingTeam";
import { router } from "@inertiajs/react";

// Register Chart.js components
ChartJS.register(
    CategoryScale,
    LinearScale,
    BarElement,
    Tooltip,
    Legend
);

export default function CreditManagerDashboard({ role, reference, resultados }) {
    // Always show credit tab for CreditManager role, default to 'credit' if reference is empty/undefined
    const activeReference = (reference && reference !== '') ? reference : 'credit';
    
    const fundings = resultados?.fundings || {};
    const proposals = resultados?.proposals || {};
    const stages = resultados?.stages || {};
    const monthlyFundings = resultados?.monthly_fundings || {};
    const topUsers = resultados?.top_users || [];

    const handleProposalStatusClick = (statusKey) => {
        // Get stage from resultados (matches processos page stages)
        const stage = stages[statusKey];
        
        if (!stage) {
            // Default to main processos page if stage not found
            router.visit(route("processes"));
            return;
        }
        
        // Check if it's a completed stage
        if (statusKey === 'deeded' || statusKey === 'discontinued' || statusKey === 'refused') {
            // Map to completed status slug
            const completedStatusMap = {
                'deeded': 'escriturados',
                'discontinued': 'descontinuados',
                'refused': 'cancelados',
            };
            const completedStatus = completedStatusMap[statusKey];
            router.visit(route('process.completed', { status: completedStatus }));
        } else {
            // Navigate to stage page (pending statuses)
            // Construct URL manually with proper encoding to match processos page behavior
            const encodedStage = encodeURIComponent(stage);
            router.visit(`/processos/etapa/${encodedStage}`);
        }
    };

    const handleUserClick = (userId, userName) => {
        if (userId && userName) {
            // Navigate to processos filtered by issuer (user)
            const encodedIssuer = encodeURIComponent(userName);
            router.visit(route("process.issuer", { issuer: encodedIssuer }));
        }
    };

    const handleFundingsClick = () => {
        router.visit(route("dashboard.production"));
    };

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="Crédito" path="dashboard.credit" active={activeReference === 'credit'} />
                </div>
            </div>

            {activeReference === "credit" && (
                <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
                    {/* Summary Cards */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 mb-6 sm:mb-8">
                        <div 
                            className="bg-lf-light-blue rounded-lg p-4 sm:p-6 cursor-pointer hover:opacity-90 transition-opacity"
                            onClick={handleFundingsClick}
                        >
                            <div className="text-xs sm:text-sm text-gray-600 mb-2">Total Financiamentos</div>
                            <div className="text-2xl sm:text-3xl font-bold text-primary">{fundings.total || 0}</div>
                        </div>
                        <div 
                            className="bg-lf-light-blue rounded-lg p-4 sm:p-6 cursor-pointer hover:opacity-90 transition-opacity"
                            onClick={handleFundingsClick}
                        >
                            <div className="text-xs sm:text-sm text-gray-600 mb-2">Valor Total</div>
                            <div className="text-2xl sm:text-3xl font-bold text-primary">
                                {fundings.total_amount?.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) || '0,00'}€
                            </div>
                        </div>
                        <div 
                            className="bg-lf-light-blue rounded-lg p-4 sm:p-6 cursor-pointer hover:opacity-90 transition-opacity"
                            onClick={() => handleProposalStatusClick('deeded')}
                        >
                            <div className="text-xs sm:text-sm text-gray-600 mb-2">Propostas Escrituradas</div>
                            <div className="text-2xl sm:text-3xl font-bold text-primary">{proposals.deeded || 0}</div>
                        </div>
                    </div>

                    {/* Proposal Status Cards */}
                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 sm:gap-4 mb-6 sm:mb-8">
                        <div 
                            className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4 cursor-pointer hover:border-primary hover:shadow-md transition-all"
                            onClick={() => handleProposalStatusClick('pending_deed')}
                        >
                            <div className="text-xs text-gray-600 mb-1">Pendentes Escritura</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.pending_deed || 0}</div>
                        </div>
                        <div 
                            className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4 cursor-pointer hover:border-primary hover:shadow-md transition-all"
                            onClick={() => handleProposalStatusClick('pending_validation')}
                        >
                            <div className="text-xs text-gray-600 mb-1">Pendentes Validação</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.pending_validation || 0}</div>
                        </div>
                        <div 
                            className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4 cursor-pointer hover:border-primary hover:shadow-md transition-all"
                            onClick={() => handleProposalStatusClick('pending_acceptance')}
                        >
                            <div className="text-xs text-gray-600 mb-1">Pendentes Aceitação</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.pending_acceptance || 0}</div>
                        </div>
                        <div 
                            className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4 cursor-pointer hover:border-primary hover:shadow-md transition-all"
                            onClick={() => handleProposalStatusClick('discontinued')}
                        >
                            <div className="text-xs text-gray-600 mb-1">Descontinuadas</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.discontinued || 0}</div>
                        </div>
                        <div 
                            className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4 cursor-pointer hover:border-primary hover:shadow-md transition-all"
                            onClick={() => handleProposalStatusClick('refused')}
                        >
                            <div className="text-xs text-gray-600 mb-1">Recusadas</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.refused || 0}</div>
                        </div>
                        <div 
                            className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4 cursor-pointer hover:border-primary hover:shadow-md transition-all"
                            onClick={() => handleProposalStatusClick('deeded')}
                        >
                            <div className="text-xs text-gray-600 mb-1">Escrituradas</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.deeded || 0}</div>
                        </div>
                    </div>

                    <div className="flex flex-col lg:flex-row gap-6 sm:gap-8">
                        {/* Monthly Fundings Chart */}
                        <div className="flex flex-col w-full lg:w-2/3 min-w-0">
                            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                                <span className="text-primary font-black text-lg sm:text-xl">
                                    Financiamentos Mensais
                                </span>
                            </div>
                            <div className="bg-primary-light rounded-3xl p-3 sm:p-4 h-64">
                                <Bar
                                    data={{
                                        labels: monthlyFundings.labels || [],
                                        datasets: [{
                                            label: 'Valor (€)',
                                            data: monthlyFundings.data || [],
                                            backgroundColor: '#00a4df',
                                            borderColor: '#00a4df',
                                            borderRadius: 50,
                                            barPercentage: 0.4,
                                            categoryPercentage: 0.9,
                                        }]
                                    }}
                                    options={{
                                        responsive: true,
                                        maintainAspectRatio: false,
                                        plugins: {
                                            legend: {
                                                display: false
                                            },
                                            tooltip: {
                                                callbacks: {
                                                    label: function (tooltipItem) {
                                                        return `${tooltipItem.raw?.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}€`;
                                                    }
                                                }
                                            }
                                        },
                                        scales: {
                                            x: {
                                                ticks: {
                                                    color: "#00ADEF",
                                                    font: {
                                                        size: 14,
                                                        weight: "bold",
                                                    },
                                                    maxRotation: 0,
                                                    minRotation: 0,
                                                },
                                                grid: {
                                                    display: false,
                                                },
                                            },
                                            y: {
                                                ticks: {
                                                    color: "#00ADEF",
                                                    font: {
                                                        size: 14,
                                                        weight: "bold",
                                                    },
                                                    callback: function(value) {
                                                        return value.toLocaleString("de-DE") + '€';
                                                    }
                                                },
                                                beginAtZero: true,
                                                grid: {
                                                    color: "#00ADEF",
                                                },
                                            },
                                        },
                                    }}
                                />
                            </div>
                        </div>

                        {/* Top Users */}
                        <div className="flex flex-col w-full lg:w-1/3 min-w-0">
                            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                                <span className="text-primary font-black text-lg sm:text-xl">
                                    Top Utilizadores
                                </span>
                            </div>
                            <RankingTeam 
                                itens={topUsers.map(user => ({
                                    id: user.id,
                                    name: user.name,
                                    email: user.email,
                                    value: user.value,
                                    avatar: user.avatar,
                                    fundings_total: user.value,
                                    fundings_count: user.count
                                }))}
                                onItemClick={(userId, userName) => handleUserClick(userId, userName)}
                            />
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}












