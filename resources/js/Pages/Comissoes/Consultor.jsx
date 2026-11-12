import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ComissaoMonth from "@/Components/Comissoes/ComissaoMonth";
import { Link } from "@inertiajs/react";

export default function ComissoesConsultor({ auth, role, reference, resultados, commissionPolicies, pendingReceipt, pendingPayment, paid, monthlySummaries, period = null, unpublishedNotice = null, debtBalance = 0, retentionFundTotal = 0, canOpenCommissionsDashboard = false, canOpenCommissionSavings = false }) {
    const isMockMode = auth?.user?.roles?.includes('Trainee') || false;
    
    return (
        <ComissoesLayout auth={auth} news={true}>
            {canOpenCommissionsDashboard && (
                <div className="mb-4">
                    <Link href={route("commissions.dashboard")} className="text-primary underline font-semibold">
                        Painel de comissões: pagas e por pagar
                    </Link>
                </div>
            )}
            {canOpenCommissionSavings && (
                <div className="mb-4">
                    <Link href={route("commissions.savings")} className="text-primary underline font-semibold">
                        Comissões a guardar: em atraso e cancelados
                    </Link>
                </div>
            )}
            {period && (
                <div className="mb-4 flex flex-wrap items-center gap-3" role="status">
                    <span>Filtro dos recibos: {String(period.month).padStart(2, '0')}/{period.year} (os restantes separadores mantêm os filtros habituais)</span>
                    <Link href={route('comissoes')} className="underline">Ver todos os meses</Link>
                </div>
            )}
            {unpublishedNotice && (
                <div className="mb-6 rounded-lg border border-accent/40 bg-white p-4 text-sm text-primary" role="status" data-testid="comissoes-unpublished-notice">
                    {unpublishedNotice}
                </div>
            )}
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
            
            <ComissaoMonth
                commissionPolicies={commissionPolicies}
                pendingReceipt={pendingReceipt}
                pendingPayment={pendingPayment}
                paid={paid}
                monthlySummaries={monthlySummaries}
                debtBalance={debtBalance}
                retentionFundTotal={retentionFundTotal}
            />
        </ComissoesLayout>
    );
}
