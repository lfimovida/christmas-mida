import ComissoesLayout from "@/Layouts/ComissoesLayout";
import { Link } from "@inertiajs/react";
import FinancialCommissionList from "@/Components/Comissoes/FinancialCommissionList";

export default function ComissoesFinancial({ auth, commissions, users, filters, canOpenCommissionsDashboard = false, canOpenOverduePremiums = false, canOpenCommissionSavings = false }) {
    const isMockMode = auth?.user?.roles?.includes('Trainee') || false;
    
    return (
        <ComissoesLayout auth={auth} news={true}>
            {(canOpenCommissionsDashboard || canOpenOverduePremiums || canOpenCommissionSavings) && (
                <div className="mb-4 flex flex-wrap gap-x-6 gap-y-2">
                    {canOpenCommissionsDashboard && (
                        <Link href={route("commissions.dashboard")} className="text-primary underline font-semibold">
                            Painel de comissões: pagas e por pagar
                        </Link>
                    )}
                    {/* LF-1652 — antes sem ligação em lado nenhum. */}
                    {canOpenOverduePremiums && (
                        <Link href={route("commissions.overdue")} className="text-primary underline font-semibold">
                            Prémios em atraso
                        </Link>
                    )}
                    {/* LF-1651 */}
                    {canOpenCommissionSavings && (
                        <Link href={route("commissions.savings")} className="text-primary underline font-semibold">
                            Comissões a guardar: em atraso e cancelados
                        </Link>
                    )}
                </div>
            )}
            {/* Mock Mode Banner */}
            {isMockMode && (
                <div className="mb-6 bg-warning-light border-2 border-warning rounded-2xl p-4">
                    <div className="flex items-center gap-2 mb-2">
                        <span className="text-2xl">⚠️</span>
                        <h3 className="text-lg font-black text-warning uppercase">
                            Modo de Treino
                        </h3>
                    </div>
                    <p className="text-sm text-warning">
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





