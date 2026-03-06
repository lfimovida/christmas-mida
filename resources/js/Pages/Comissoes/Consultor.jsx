import ComissoesLayout from "@/Layouts/ComissoesLayout";
import ComissaoMonth from "@/Components/Comissoes/ComissaoMonth";

export default function ComissoesConsultor({ auth, role, reference, resultados, commissionPolicies, pendingReceipt, pendingPayment, paid, monthlySummaries, debtBalance = 0, retentionFundTotal = 0 }) {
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
