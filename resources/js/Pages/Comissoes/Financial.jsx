import ComissoesLayout from "@/Layouts/ComissoesLayout";
import FinancialCommissionList from "@/Components/Comissoes/FinancialCommissionList";

export default function ComissoesFinancial({ auth, commissions, users, filters }) {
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
            
            <FinancialCommissionList 
                commissions={commissions || []}
                users={users || []}
                initialFilters={filters || {}}
            />
        </ComissoesLayout>
    );
}





