import ComissoesLayout from "@/Layouts/ComissoesLayout";
import CEODebugCommissionList from "@/Components/Comissoes/CEODebugCommissionList";

export default function ComissoesCEODebug({ auth, commissions, users, aggregatedTotals, filters }) {
    const isMockMode = auth?.user?.roles?.includes('Trainee') || false;
    
    return (
        <ComissoesLayout auth={auth} news={true}>
            {/* Mock Mode Banner */}
            {isMockMode && (
                <div className="mb-6 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                    <div className="flex items-center gap-2 mb-2">
                        <span className="text-2xl">⚠️</span>
                        <h3 className="text-lg font-black text-orange-800 uppercase">
                            Modo de Treino
                        </h3>
                    </div>
                    <p className="text-sm text-orange-700">
                        <strong>Dados não são reais.</strong> Todas as ações neste modo são simuladas e não afetarão dados reais do sistema.
                    </p>
                </div>
            )}

            {/* Debug Info Banner */}
            <div className="mb-6 bg-blue-100 border-2 border-blue-400 rounded-lg p-4">
                <div className="flex items-center gap-2 mb-2">
                    <span className="text-2xl">🔍</span>
                    <h3 className="text-lg font-black text-blue-800 uppercase">
                        Página de Debug de Comissões
                    </h3>
                </div>
                <p className="text-sm text-blue-700">
                    Esta página permite visualizar e validar os cálculos de comissões para um determinado período. 
                    Use os filtros abaixo para selecionar o intervalo de datas desejado.
                </p>
            </div>
            
            <CEODebugCommissionList 
                commissions={commissions || []}
                users={users || []}
                aggregatedTotals={aggregatedTotals || {}}
                initialFilters={filters || {}}
            />
        </ComissoesLayout>
    );
}
