import NavButton from "@/Components/Dashboard/NavButton";
import Chart from "@/Components/Chart";
import RankingTeam from "@/Components/Dashboard/RankingTeam";

export default function CreditManagerDashboard({ role, reference, resultados }) {
    const fundings = resultados?.fundings || {};
    const proposals = resultados?.proposals || {};
    const monthlyFundings = resultados?.monthly_fundings || {};
    const topUsers = resultados?.top_users || [];

    return (
        <>
            <div className="flex flex-col sm:flex-row justify-start sm:justify-end gap-2 sm:gap-0 overflow-x-auto pb-2 sm:pb-0">
                <div className="flex gap-2 sm:gap-0 min-w-max sm:min-w-0">
                    <NavButton label="Crédito" path="dashboard.credit" active={reference === 'credit'} />
                </div>
            </div>

            {reference === "credit" && (
                <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
                    {/* Summary Cards */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-6 mb-6 sm:mb-8">
                        <div className="bg-lf-light-blue rounded-lg p-4 sm:p-6">
                            <div className="text-xs sm:text-sm text-gray-600 mb-2">Total Financiamentos</div>
                            <div className="text-2xl sm:text-3xl font-bold text-primary">{fundings.total || 0}</div>
                        </div>
                        <div className="bg-lf-light-blue rounded-lg p-4 sm:p-6">
                            <div className="text-xs sm:text-sm text-gray-600 mb-2">Valor Total</div>
                            <div className="text-2xl sm:text-3xl font-bold text-primary">
                                {fundings.total_amount?.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 }) || '0,00'}€
                            </div>
                        </div>
                        <div className="bg-lf-light-blue rounded-lg p-4 sm:p-6">
                            <div className="text-xs sm:text-sm text-gray-600 mb-2">Propostas Escrituradas</div>
                            <div className="text-2xl sm:text-3xl font-bold text-primary">{proposals.deeded || 0}</div>
                        </div>
                    </div>

                    {/* Proposal Status Cards */}
                    <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 sm:gap-4 mb-6 sm:mb-8">
                        <div className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4">
                            <div className="text-xs text-gray-600 mb-1">Pendentes Escritura</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.pending_deed || 0}</div>
                        </div>
                        <div className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4">
                            <div className="text-xs text-gray-600 mb-1">Pendentes Validação</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.pending_validation || 0}</div>
                        </div>
                        <div className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4">
                            <div className="text-xs text-gray-600 mb-1">Pendentes Aceitação</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.pending_acceptance || 0}</div>
                        </div>
                        <div className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4">
                            <div className="text-xs text-gray-600 mb-1">Descontinuadas</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.discontinued || 0}</div>
                        </div>
                        <div className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4">
                            <div className="text-xs text-gray-600 mb-1">Recusadas</div>
                            <div className="text-lg sm:text-xl font-bold text-primary">{proposals.refused || 0}</div>
                        </div>
                        <div className="bg-white border border-gray-200 rounded-lg p-3 sm:p-4">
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
                            <Chart
                                type="bar"
                                data={{
                                    labels: monthlyFundings.labels || [],
                                    datasets: [{
                                        label: 'Valor (€)',
                                        data: monthlyFundings.data || [],
                                        backgroundColor: '#00a4df',
                                        borderColor: '#00a4df',
                                        borderWidth: 1
                                    }]
                                }}
                                options={{
                                    responsive: true,
                                    maintainAspectRatio: true,
                                    scales: {
                                        y: {
                                            beginAtZero: true
                                        }
                                    }
                                }}
                            />
                        </div>

                        {/* Top Users */}
                        <div className="flex flex-col w-full lg:w-1/3 min-w-0">
                            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                                <span className="text-primary font-black text-lg sm:text-xl">
                                    Top Utilizadores
                                </span>
                            </div>
                            <RankingTeam itens={topUsers.map(user => ({
                                id: user.id,
                                name: user.name,
                                email: user.email,
                                value: user.value,
                                avatar: user.avatar,
                                fundings_total: user.value,
                                fundings_count: user.count
                            }))} />
                        </div>
                    </div>
                </div>
            )}
        </>
    );
}












